<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CorrectiveAction;
use App\Models\Factory;
use App\Models\Machine;
use App\Models\ProductionLine;
use App\Models\User;
use App\Models\UserAssignment;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A supervisor's wrong location choice must come back as a form error,
 * not as a bare "403 Forbidden" / "422" page.
 */
class CorrectiveActionValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;
    private Factory $factory;
    private ProductionLine $line;
    private ProductionLine $otherLine;
    private Machine $machine;

    protected function setUp(): void
    {
        parent::setUp();

        $company = Company::create(['name' => 'Akash', 'code' => 'AK', 'is_active' => true]);

        $this->supervisor = User::create([
            'name' => 'Supervisor',
            'email' => 'ps@example.com',
            'password' => 'password',
            'role' => UserRole::PRODUCTION_SUPERVISOR,
            'company_id' => $company->id,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $this->factory = Factory::create(['company_id' => $company->id, 'name' => 'F1', 'factory_code' => 'F1', 'status' => 'active']);
        $otherFactory = Factory::create(['company_id' => $company->id, 'name' => 'F2', 'factory_code' => 'F2', 'status' => 'active']);
        $this->line = ProductionLine::create(['company_id' => $company->id, 'factory_id' => $this->factory->id, 'name' => 'L1', 'code' => 'L1', 'status' => 'active']);
        $this->otherLine = ProductionLine::create(['company_id' => $company->id, 'factory_id' => $otherFactory->id, 'name' => 'L2', 'code' => 'L2', 'status' => 'active']);
        $this->machine = Machine::create(['company_id' => $company->id, 'production_line_id' => $this->line->id, 'name' => 'M1', 'machine_code' => 'M1', 'status' => 'active']);

        UserAssignment::create([
            'company_id' => $company->id,
            'user_id' => $this->supervisor->id,
            'factory_id' => $this->factory->id,
            'production_line_id' => $this->line->id,
            'machine_id' => $this->machine->id,
            'assigned_at' => now(),
            'status' => 'active',
        ]);
    }

    private function submit(array $location)
    {
        return $this->actingAs($this->supervisor)
            ->from(route('production-supervisor.corrective-actions.create'))
            ->post(route('production-supervisor.corrective-actions.store'), $location + [
                'title' => 'Recalibrate',
                'instruction' => 'Recalibrate the tension unit.',
                'priority' => 'medium',
            ]);
    }

    public function test_factory_only_choice_for_machine_assignment_is_a_form_error(): void
    {
        $this->submit(['factory_id' => $this->factory->id])
            ->assertRedirect(route('production-supervisor.corrective-actions.create'))
            ->assertSessionHasErrors('factory_id');

        $this->assertSame(0, CorrectiveAction::count());
    }

    public function test_machine_without_line_is_a_form_error(): void
    {
        $this->submit(['factory_id' => $this->factory->id, 'machine_id' => $this->machine->id])
            ->assertSessionHasErrors('production_line_id');
    }

    public function test_line_from_another_factory_is_a_form_error(): void
    {
        $this->submit(['factory_id' => $this->factory->id, 'production_line_id' => $this->otherLine->id])
            ->assertSessionHasErrors('production_line_id');
    }

    public function test_assigned_location_is_recorded(): void
    {
        $this->submit([
            'factory_id' => $this->factory->id,
            'production_line_id' => $this->line->id,
            'machine_id' => $this->machine->id,
        ])->assertRedirect(route('production-supervisor.corrective-actions.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, CorrectiveAction::count());
    }
}
