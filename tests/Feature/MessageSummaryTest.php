<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RegenerateTelephonyConfig;
use App\Models\AgentPersona;
use App\Models\CallSessionState;
use App\Models\Extension;
use App\Models\IntakeFlow;
use App\Models\IntakeFlowStep;
use App\Models\IntakeFlowTransition;
use App\Models\IntakeGoal;
use App\Models\Message;
use App\Models\Orchestration;
use App\Models\Team;
use App\Models\User;
use App\Services\Flows\PostCallActions;
use App\Services\Messages\MessageSummaryBuilder;
use Database\Seeders\PermissionCatalogSeeder;
use Database\Seeders\SuperAdminRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesOrbitalUsers;
use Tests\TestCase;

/**
 * The summary saved on an AI-taken message: laid out by the
 * orchestration's Save Summary step, or every field on its own line.
 */
class MessageSummaryTest extends TestCase
{
    use CreatesOrbitalUsers;
    use RefreshDatabase;

    private const WORKER = ['Authorization' => 'Bearer worker-secret'];

    private Team $team;

    private Orchestration $orchestration;

    private IntakeFlow $intake;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('asterisk-config');
        Bus::fake([RegenerateTelephonyConfig::class]);
        config(['services.agent_worker.token' => 'worker-secret', 'mail.default' => 'array']);

        foreach (['gather_intake_fields', 'save_message', 'save_summary'] as $key) {
            IntakeGoal::firstOrCreate(['key' => $key], ['name' => $key]);
        }

        $this->team = Team::forceCreate(['user_id' => User::factory()->create()->id, 'name' => 'Smith Dental', 'personal_team' => false]);
        $this->orchestration = Orchestration::withoutGlobalScopes()->forceCreate(['team_id' => $this->team->id, 'name' => 'Default']);
        $this->intake = $this->flow('Intake & message', [
            ['gather_intake_fields', ['prompt' => 'A few details.']],
            ['save_message', ['include_slots' => ['caller_name', 'callback_number', 'reason']]],
        ]);

        $persona = AgentPersona::withoutGlobalScopes()->create(['team_id' => $this->team->id, 'name' => 'Steph', 'role' => 'receptionist']);
        $persona->forceFill(['default_flow_id' => $this->intake->id])->save();
        Extension::withoutGlobalScopes()->create([
            'team_id' => $this->team->id, 'number' => '1001', 'type' => 'ai_agent',
            'assignable_type' => AgentPersona::class, 'assignable_id' => $persona->id, 'is_active' => true,
        ]);
    }

    /** @param  list<array{0: string, 1: array<string, mixed>}>  $steps */
    private function flow(string $name, array $steps): IntakeFlow
    {
        $flow = IntakeFlow::withoutGlobalScopes()->create([
            'team_id' => $this->team->id, 'orchestration_id' => $this->orchestration->id, 'name' => $name,
            'trigger_type' => 'subflow', 'kind' => IntakeFlow::KIND_CALL_FLOW, 'is_active' => true,
        ]);
        foreach ($steps as $i => [$key, $params]) {
            IntakeFlowStep::create(['flow_id' => $flow->id, 'intake_goal_id' => IntakeGoal::where('key', $key)->value('id'), 'position' => $i, 'step_params' => $params]);
        }

        return $flow;
    }

    /** @param  array<string, string>  $fields */
    private function placeCall(string $key, array $fields): Message
    {
        $this->postJson("/api/call-sessions/{$key}/context", ['caller_number' => '+16148220019', 'called_number' => '+18325790579', 'extension' => '1001'], self::WORKER)->assertOk();
        foreach ($fields as $field => $value) {
            $this->postJson("/api/call-sessions/{$key}/field", ['key' => $field, 'value' => $value, 'extension' => '1001'], self::WORKER)->assertOk();
        }
        $this->postJson("/api/call-sessions/{$key}/end", ['reason' => 'caller_hung_up', 'extension' => '1001'], self::WORKER)->assertOk();

        CallSessionState::where('session_key', $key)->sole();

        return Message::withoutGlobalScopes()->where('team_id', $this->team->id)->sole();
    }

    public function test_without_a_summary_step_every_field_is_kept(): void
    {
        $message = $this->placeCall('s1', [
            'caller_name' => 'Pat Lee',
            'callback_number' => '6145550100',
            'account_number' => 'A-1234',
            'reason' => 'Needs to reschedule Tuesday',
        ]);

        $this->assertSame('Needs to reschedule Tuesday', $message->reason);
        $this->assertSame(
            "Caller name: Pat Lee\nCaller phone: 6145550100\nReason: Needs to reschedule Tuesday\nAccount number: A-1234",
            $message->summary,
        );
    }

    public function test_the_save_summary_template_lays_out_the_message(): void
    {
        $wrapUp = $this->flow('Wrap up', [
            ['save_summary', ['summary_template' => "{{ caller_name }} (acct {{ account_number }}) called about: {{ reason }}\nCall back: {{ callback_number }}"]],
        ]);
        IntakeFlowTransition::create(['from_flow_id' => $this->intake->id, 'to_flow_id' => $wrapUp->id, 'description' => 'continue', 'priority' => 10]);

        $message = $this->placeCall('s2', [
            'caller_name' => 'Pat Lee',
            'callback_number' => '6145550100',
            'account_number' => 'A-1234',
            'reason' => 'Needs to reschedule Tuesday',
        ]);

        $this->assertSame(
            "Pat Lee (acct A-1234) called about: Needs to reschedule Tuesday\nCall back: 6145550100",
            $message->summary,
        );
    }

    public function test_the_ai_is_not_asked_to_write_the_summary(): void
    {
        $this->assertContains('save_summary', PostCallActions::ACTION_KEYS);
    }

    public function test_the_editor_can_preview_a_summary_without_saving_anything(): void
    {
        $this->seed(PermissionCatalogSeeder::class);
        $this->seed(SuperAdminRoleSeeder::class);

        $this->actingAs($this->makeUserWithTeamlessRole('manager'))
            ->postJson("/api/admin/orchestrations/{$this->orchestration->id}/test-step", [
                'intake_goal_key' => 'save_summary',
                'step_params' => ['summary_template' => 'From {{ caller_name }}: {{ reason }}'],
                'fields' => ['caller_name' => 'Pat', 'reason' => 'Billing'],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('preview.summary', 'From Pat: Billing');

        $this->assertSame(0, Message::withoutGlobalScopes()->count());
    }

    public function test_default_layout_skips_blanks_and_duplicates(): void
    {
        $summary = app(MessageSummaryBuilder::class)->defaultSummary([
            'name' => 'Pat',
            'caller_name' => 'Pat',
            'notes' => '',
            'is_emergency' => false,
            'times' => ['Mon', 'Tue'],
        ]);

        $this->assertSame("Caller name: Pat\nIs emergency: No\nTimes: Mon, Tue", $summary);
    }
}
