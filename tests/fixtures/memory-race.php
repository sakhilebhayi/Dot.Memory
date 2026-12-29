<?php

/*
 * Six processes write to the same record, or about the same person, at the same moment. Nothing is written twice, nothing is lost, and nothing
 * stays behind about somebody who was erased. The test suite cannot show this: it has one connection. It commits rows: never for a real database.
 */

use App\Http\Controllers\Participation\ParticipationController;
use App\Models\LoopRecord;
use App\Models\OpsIncident;
use App\Models\ParticipationConsent;
use App\Models\User;
use App\Services\Knowledge\KnowledgeRecommendations;
use App\Services\Participation\ParticipationStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as Web;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
// Laravel shows an error it was not expecting and then ends with success: here that has to count as a failure.
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'FAIL '.$e::class.': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n");
    exit(1);
});
app()->isProduction() && exit('never in production');

$json = fn (string $method, string $path, array $body, ?string $token = null): Request => Request::create($path, $method, server: array_filter([
    'HTTP_AUTHORIZATION' => $token ? "Bearer {$token}" : null, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
]), content: json_encode($body));

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    $web = fn (string $method, string $path, array $body): Response => app(Web::class)->handle($json($method, $path, $body, $id['tokens'][$n] ?? $id['token']));
    $signals = fn (array $body): JsonResponse => app(ParticipationController::class)->storeEvents($json('POST', '/', $body));
    $event = fn (string $key, string $who, string $topic = 'pricing'): array => ['event_id' => $key, 'user_uuid' => $who, 'occurred_at' => '2026-12-01T08:00:00Z', 'topic' => $topic, 'kind' => 'accepted', 'contribution_ref' => 'answer-1'];
    $store = app(ParticipationStore::class);
    $do = match ($argv[1]) {
        'incident' => fn () => $web('POST', '/api/ops/incidents', $id['incident']),
        'result' => fn () => $web('PATCH', "/api/ops/incidents/{$id['uid']}", ['tests_result' => "result {$n}"]),
        // One says it is solved, five send the old message again.
        'solved' => fn () => $n === 0 ? $web('PATCH', "/api/ops/incidents/{$id['uid']}", ['status' => 'resolved']) : $web('POST', '/api/ops/incidents', ['tests_result' => "again {$n}"] + $id['incident']),
        'loop' => fn () => $web('POST', '/api/intelligence/events', ['event_id' => $id['keys'][$n] ?? $id['key'], 'loop_id' => 'loop-1', 'platform' => 'dot-mines', 'subject_type' => 'machine', 'subject_id' => 'm-1', 'occurred_at' => '2026-12-01T08:00:00Z']),
        'signal' => fn () => $signals($event($id['keys'][$n] ?? $id['key'], $id['who'])),
        'pair' => fn () => $signals(['events' => array_map(fn (string $who): array => $event("{$id['key']}-{$n}-".substr($who, 0, 8), $who), $n % 2 ? array_reverse($id['pair']) : $id['pair'])]),
        'yes' => fn () => $store->setConsent($id['who'], true),
        'erase' => fn () => $n === 0 ? $store->erase($id['who']) : $signals($event("{$id['key']}-{$n}", $id['who'])),
        'revoke' => fn () => $n === 0 ? $store->setConsent($id['who'], false) : $signals($event("{$id['key']}-{$n}", $id['who'])),
        'sweep' => function () use ($n, $id, $store, $signals, $event) {
            for ($i = 0; $i < 15; $i++) {
                $n === 0 ? $store->prune() : $store->setConsent($id['many'][$n][$i], true);
                $n === 0 || $signals($event("{$id['key']}-{$n}-{$i}", $id['many'][$n][$i]));
            }
        },
        'outcome' => fn () => app(KnowledgeRecommendations::class)->recordOutcome($id['key'], 'adopted', 'moderator-1'),
        'replay' => fn () => Cache::store('database')->add($id['key'], 1, 600) ? null : new JsonResponse([], 409),
    };
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    if ($n === 0 && in_array($argv[1], ['erase', 'revoke', 'solved'], true)) {
        usleep(random_int(0, 25000)); // in the middle of the others, not always before them
    }
    $answer = $do();
    if ($answer instanceof Response && $answer->getStatusCode() >= 500) {
        fwrite(STDERR, (string) ($answer->exception?->getMessage() ?? $answer->getStatusCode()));
        exit(1);
    }
    echo $answer instanceof Response && $answer->getStatusCode() >= 400 ? 'refused' : 'fine';
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.2);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)], timeout: 60, env: [
        'APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null',
    ]), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());

    return array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr(preg_replace('/ in \/.*/s', '', $p->getErrorOutput().$p->getOutput()), 0, 260))), $all));
}

$bad = 0;
/** @param array<string, int>|null $want null: any mix of done and refused, but no fault */
$say = function (string $what, int $round, bool $ok, array $said, string $found, ?array $want = ['fine' => 6]) use (&$bad): void {
    ksort($said);
    $ok = $ok && ($want === null ? array_diff(array_keys($said), ['fine', 'refused']) === [] : $said === $want);
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};
$service = User::factory()->create(['email' => 'race-'.str()->uuid().'@example.test']);
$token = fn (string $name): string => $service->createToken($name, ['*'])->plainTextToken;
$rows = fn (string $who): int => DB::table('loop_records')->where('subject_id', $who)->count();
$agreed = function (): string {
    app(ParticipationStore::class)->setConsent($who = (string) Str::uuid(), true);

    return $who;
};

for ($round = 1; $round <= 3; $round++) {
    $mine = $token('dot-guardian');
    $payload = fn (string $uid): array => ['incident_uid' => $uid, 'platform' => 'dot-mines', 'environment' => 'production', 'detection_source' => 'guardian', 'signature' => 'queue-stopped', 'component' => 'queue', 'severity' => 'sev2', 'status' => 'open', 'detected_at' => '2026-12-01 08:00:00', 'record' => ['note' => 'Zoë 名前 😀']];
    $revisions = fn (string $uid) => DB::table('record_revisions')->where('record_key', $uid);
    $seed = fn (?string $writer): string => tap(OpsIncident::factory()->create(['status' => 'open', 'tests_result' => 'first', 'resolved_at' => null])->forceFill(['writer' => $writer]), fn ($i) => $i->save())->incident_uid;

    $uid = 'race-'.Str::random(10);
    $said = six('incident', ['token' => $mine, 'incident' => $payload($uid)]);
    $found = [OpsIncident::where('incident_uid', $uid)->count(), $revisions($uid)->count()];
    $say('one new incident sent six times', $round, $found === [1, 0], $said, "{$found[0]} incident, {$found[1]} earlier versions");

    $uid = $seed('dot-guardian');
    $said = six('result', ['token' => $mine, 'uid' => $uid]);
    $seen = $revisions($uid)->pluck('previous')->map(fn (string $p) => decrypt($p)['tests_result'])->push(OpsIncident::where('incident_uid', $uid)->value('tests_result'))->unique()->count();
    $say('six changes of one incident', $round, $seen === 7, $said, "{$seen} of 7 values can be read back");

    $uid = $seed('dot-guardian');
    $said = six('solved', ['token' => $mine, 'uid' => $uid, 'incident' => $payload($uid)]);
    $found = OpsIncident::where('incident_uid', $uid)->first();
    $say('one incident is solved while old messages come in again', $round, $found->status === 'resolved' && $found->resolved_at !== null, $said, "it is {$found->status}");

    $uid = $seed(null);
    $said = six('result', ['tokens' => array_map(fn (int $n): string => $token("service-{$n}"), range(0, 5)), 'uid' => $uid]);
    $say('six services change an incident nobody owns', $round, $revisions($uid)->count() === 1, $said, $revisions($uid)->count().' of them owns it', ['fine' => 1, 'refused' => 5]);

    $key = 'race-'.Str::random(10);
    $said = six('loop', ['token' => $mine, 'key' => $key]);
    $found = LoopRecord::where('event_id', $key)->count();
    $say('one new event sent six times', $round, $found === 1, $said, "{$found} record");

    $said = six('loop', ['token' => $mine, 'keys' => ["{$key}-a", "{$key}-A", "{$key}-á", "{$key}-Á", "{$key}-ä", "{$key}-b"]]);
    $found = LoopRecord::where('loop_id', 'loop-1')->where('event_id', 'like', "{$key}-%")->count();
    $say('six events whose names differ in capitals and accents', $round, $found === 6, $said, "{$found} records");

    $who = $agreed();
    $said = six('signal', ['who' => $who, 'keys' => array_map(fn (int $n): string => "{$key}-s{$n}", range(0, 5))]);
    $say('six answers of one person', $round, $rows($who) === 6, $said, "{$rows($who)} written down");

    $who = $agreed();
    $said = six('signal', ['who' => $who, 'key' => "{$key}-one"]);
    $say('one answer sent six times', $round, $rows($who) === 1, $said, "{$rows($who)} written down");

    $pair = [$agreed(), $agreed()];
    $said = six('pair', ['pair' => $pair, 'key' => "{$key}-p"]);
    $found = $rows($pair[0]) + $rows($pair[1]);
    $say('two people named in both orders', $round, $found === 12, $said, "{$found} written down");

    $said = six('yes', ['who' => $who = (string) Str::uuid()]);
    $found = ParticipationConsent::where('user_uuid', $who)->where('granted', true)->count();
    $say('the first yes of one person arrives six times', $round, $found === 1, $said, "{$found} consent");

    $said = six('erase', ['who' => $who = $agreed(), 'key' => "{$key}-e"]);
    $found = $rows($who) + ParticipationConsent::where('user_uuid', $who)->count();
    $say('one person is erased while answers come in', $round, $found === 0, $said, "{$found} left behind", null);

    $said = six('revoke', ['who' => $who = $agreed(), 'key' => "{$key}-r"]);
    $say('one person says no while answers come in', $round, $rows($who) === 0, $said, "{$rows($who)} left behind", null);

    $many = array_map(fn (): array => array_map(fn (): string => (string) Str::uuid(), range(1, 15)), range(0, 5));
    $said = six('sweep', ['many' => $many, 'key' => "{$key}-w"]);
    $found = DB::table('loop_records')->whereIn('subject_id', array_merge(...$many))->count();
    $say('the nightly sweep runs while 75 people say yes', $round, $found === 75, $said, "{$found} of 75 kept");

    $decision = LoopRecord::factory()->decision()->create(['event_id' => "{$key}-d", 'subject_type' => config('knowledge.subject_type'), 'signature' => config('knowledge.signature'), 'detail' => ['verdict' => 'watch']]);
    $said = six('outcome', ['key' => $decision->event_id]);
    $found = DB::table('knowledge_outcomes')->where('decision_event_id', $decision->event_id)->count();
    $say('one recommendation adopted six times', $round, $found === 1, $said, "{$found} decision");

    $said = six('replay', ['key' => "{$key}-signed"]);
    $say('one signed request arrives six times', $round, true, $said, ($said['fine'] ?? 0).' let in', ['fine' => 1, 'refused' => 5]);
}
exit($bad === 0 ? 0 : 1);
