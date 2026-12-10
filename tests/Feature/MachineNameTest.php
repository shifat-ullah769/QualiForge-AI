<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Factory;
use App\Models\Machine;
use App\Models\ProductionLine;
use App\Models\User;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A machine must not carry its production line's name, and a wrongly named
 * machine can be renamed from Manufacturing Setup.
 */
class MachineNameTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private ProductionLine $line;

    protected function setUp(): void
    {
        parent::setUp();

        $company = Company::create(['name' => 'Akash', 'code' => 'AK', 'is_active' => true]);

        $this->admin = User::create([
            'name' => 'Company Admin',
            'email' => 'ca@example.com',
            'password' => 'password',
            'role' => UserRole::COMPANY_ADMINISTRATOR,
            'company_id' => $company->id,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $factory = Factory::create(['company_id' => $company->id, 'name' => 'Main Factory', 'factory_code' => 'F1', 'status' => 'active']);
        $this->line = ProductionLine::create(['company_id' => $company->id, 'factory_id' => $factory->id, 'name' => 'Main Assembly Line', 'code' => 'L1', 'status' => 'active']);
    }

    public function test_machine_cannot_be_given_its_production_line_name(): void
    {
        $this->actingAs($this->admin)
            ->from(route('company-admin.manufacturing.index'))
            ->post(route('company-admin.machines.store'), [
                'production_line_id' => $this->line->id,
                'name' => ' main assembly line ',
                'machine_code' => 'M1',
            ])
            ->assertSessionHasErrors('name');

        $this->assertSame(0, Machine::count());
    }

    public function test_wrongly_named_machine_can_be_renamed(): void
    {
        $machine = Machine::create([
            'company_id' => $this->line->company_id,
            'production_line_id' => $this->line->id,
            'name' => 'Main Assembly Line',
            'machine_code' => 'M1',
            'status' => 'active',
        ]);

        $this->actingAs($this->admin)
            ->patch(route('company-admin.machines.rename', $machine->id), ['name' => 'Sewing Machine 01'])
            ->assertRedirect(route('company-admin.manufacturing.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame('Sewing Machine 01', $machine->fresh()->name);

        $this->actingAs($this->admin)
            ->patch(route('company-admin.machines.rename', $machine->id), ['name' => 'Main Assembly Line'])
            ->assertSessionHasErrors('name', null, 'rename_' . $machine->id);

        $this->assertSame('Sewing Machine 01', $machine->fresh()->name);
    }
}
