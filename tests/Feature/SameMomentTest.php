<?php

namespace Tests\Feature;

use App\Livewire\Memory\SlaDashboard;
use App\Models\LoopRecord;
use App\Models\OpsIncident;
use App\Models\ParticipationConsent;
use App\Models\RetrievalClass;
use App\Models\RetrievalObservation;
use App\Models\RetrievalSlaEscalation;
use App\Models\StorageTier;
use App\Models\User;
use App\Services\Api\RecordRevisions;
use App\Services\Participation\ParticipationStore;
use App\Sso\MemoryProvisioner;
use App\Support\TakeTurns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PDOException;
use Tests\TestCase;

/**
 * What the second of two writers in the same moment gets. The moment itself, with six processes, is tests/fixtures/memory-race.php.
 */
class SameMomentTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_change_made_with_an_old_copy_keeps_the_real_previous_values(): void
    {
        $incident = OpsIncident::factory()->create(['tests_result' => 'first']);
        [$one, $two] = [OpsIncident::findOrFail($incident->id), OpsIncident::findOrFail($incident->id)];
        $revisions = app(RecordRevisions::class);

        $revisions->update($one, $incident->incident_uid, ['tests_result' => 'second'], 'dot-guardian');
        $revisions->update($two, $incident->incident_uid, ['tests_result' => 'third'], 'dot-guardian');

        $kept = DB::table('record_revisions')->orderBy('id')->pluck('previous')->map(fn (string $p) => decrypt($p)['tests_result'])->all();
        $this->assertSame(['first', 'second'], $kept);
        $this->assertSame('third', $incident->fresh()->tests_result);
    }

    public function test_an_incident_nobody_owns_is_claimed_by_one_service_only(): void
    {
        $incident = OpsIncident::factory()->create();
        $incident->forceFill(['writer' => null])->save();
        $old = OpsIncident::findOrFail($incident->id);
        app(RecordRevisions::class)->update($incident, $incident->incident_uid, ['tests_result' => 'mine'], 'dot-guardian');

        $this->assertThrows(fn () => app(RecordRevisions::class)->update($old, $old->incident_uid, ['tests_result' => 'theirs'], 'dot-mines'), HttpResponseException::class);
        $this->assertSame('mine', $incident->fresh()->tests_result);
    }

    public function test_the_same_decision_with_many_decimals_is_not_a_change(): void
    {
        $record = LoopRecord::factory()->decision(0.123456789, 0.2)->create();
        app(RecordRevisions::class)->update($record->refresh(), $record->event_id, ['confidence' => 0.123456789], 'dot-brain');
        DB::table('record_revisions')->delete(); // the first writer claimed it

        app(RecordRevisions::class)->update($record->refresh(), $record->event_id, ['confidence' => 0.123456789], 'dot-brain');
        $this->assertSame(0, DB::table('record_revisions')->count());
        $this->assertSame(0.123456789, $record->fresh()->confidence);
    }

    public function test_names_that_differ_in_capitals_or_accents_are_different_records_and_dates_may_be_far_away(): void
    {
        foreach (['event-a', 'event-A', 'event-á'] as $name) {
            LoopRecord::factory()->create(['event_id' => $name, 'occurred_at' => '2041-05-01 10:00:00']);
        }

        $this->assertSame('event-A', LoopRecord::where('event_id', 'event-A')->sole()->event_id);
        $this->assertSame('2041-05-01', LoopRecord::where('event_id', 'event-á')->sole()->occurred_at->toDateString());
    }

    public function test_two_addresses_that_differ_by_an_accent_are_two_people(): void
    {
        User::factory()->create(['email' => 'josé@example.test']);

        $this->assertNull(app(MemoryProvisioner::class)->findByEmail('jose@example.test'));
        $this->assertNotNull(app(MemoryProvisioner::class)->findByEmail('José@example.test'));
    }

    public function test_the_sweep_removes_only_people_without_consent(): void
    {
        [$yes, $no] = [(string) Str::uuid(), (string) Str::uuid()];
        app(ParticipationStore::class)->setConsent($yes, true);
        foreach ([$yes, $no] as $who) {
            LoopRecord::factory()->create(['platform' => 'infodot', 'subject_type' => 'person', 'subject_id' => $who, 'source' => 'participation:accepted', 'signature' => 'expertise:pricing']);
        }

        $this->assertSame(1, app(ParticipationStore::class)->prune()['unconsented']);
        $this->assertSame([$yes], LoopRecord::pluck('subject_id')->all());
        $this->assertSame(1, ParticipationConsent::count());
    }

    public function test_the_first_answer_to_a_breach_stays(): void
    {
        $tier = StorageTier::create(['code' => 'warm', 'name' => 'Warm', 'backing' => 'Warm store']);
        $class = RetrievalClass::create(['class_key' => 'retr:audit:warm', 'name' => 'Audit', 'serves' => 'Audits', 'storage_tier_id' => $tier->id, 'p95_target_ms' => 2000, 'completeness_required' => true, 'breach_action' => 'tell somebody']);
        $seen = RetrievalObservation::create(['retrieval_class_id' => $class->id, 'window_start' => now(), 'window_end' => now(), 'p95_latency_ms' => 9000, 'sla_met' => false]);
        $breach = RetrievalSlaEscalation::create(['retrieval_class_id' => $class->id, 'retrieval_observation_id' => $seen->id, 'breach_action' => 'tell somebody', 'status' => 'open', 'detected_at' => now()]);

        foreach (['First answer', 'Second answer'] as $answer) {
            Livewire::actingAs(User::factory()->withPersonalTeam()->create())->test(SlaDashboard::class)
                ->call('startAcknowledging', $breach->id)->set('resolutionDetail', $answer)->call('confirmAcknowledge');
        }

        $this->assertSame('First answer', $breach->fresh()->resolution_detail);
    }

    /** On a database of its own: inside another transaction, as every other test here is, nothing is tried again. */
    public function test_a_change_the_database_ends_starts_again_and_is_saved(): void
    {
        config(['database.connections.turns' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('turns');

        try {
            Schema::create('things', function ($table) {
                $table->id();
                $table->string('name');
            });
            $thing = new class extends Model
            {
                protected $table = 'things';

                protected $guarded = [];

                public $timestamps = false;
            };
            $thing->fill(['name' => 'old'])->save();
            $tries = 0;

            TakeTurns::on($thing, function () use ($thing, &$tries) {
                $thing->update(['name' => 'new']);
                if (++$tries === 1) {
                    throw new QueryException('turns', 'update things', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
                }
            }, $thing);

            $this->assertSame(2, $tries);
            $this->assertSame('new', DB::table('things')->value('name'));
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('turns');
        }
    }
}
