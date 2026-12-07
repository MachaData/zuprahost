<?php

namespace Tests\Feature;

use App\Filament\Resources\ClientResource\Pages\CreateClient;
use App\Filament\Resources\ClientResource\Pages\EditClient;
use App\Filament\Resources\ClientResource\RelationManagers\HostingsRelationManager;
use App\Models\Client;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El alta de cliente crea el acceso al portal en el mismo paso, para que
 * nadie termine con un cliente que no puede iniciar sesión.
 */
class ClientCreationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Administrador');
        $this->actingAs($this->admin);
    }

    protected function form(array $overrides = []): array
    {
        return array_merge([
            'type' => 'natural',
            'status' => 'activo',
            'name' => 'Nuevo Cliente',
            'document_type' => 'dni',
            'document_number' => '44556677',
            'email' => 'nuevo@test.com',
            'country' => 'Perú',
        ], $overrides);
    }

    public function test_creating_a_client_with_portal_access_creates_a_working_login(): void
    {
        Livewire::test(CreateClient::class)
            ->fillForm($this->form([
                'create_portal_access' => true,
                'portal_password' => 'Secreto-Fuerte#2026',
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $user = User::where('email', 'nuevo@test.com')->first();

        $this->assertNotNull($user, 'Se debe crear el usuario de acceso.');
        $this->assertTrue($user->hasRole('Cliente'));
        $this->assertNotNull($user->client, 'El usuario debe quedar vinculado al cliente.');
        $this->assertTrue(Auth::attempt(['email' => 'nuevo@test.com', 'password' => 'Secreto-Fuerte#2026']));

        // Y entra de verdad al portal.
        $this->actingAs($user)->get('/panel')->assertOk();
    }

    public function test_creating_a_client_without_portal_access_creates_no_user(): void
    {
        Livewire::test(CreateClient::class)
            ->fillForm($this->form(['email' => 'sinacceso@test.com', 'create_portal_access' => false]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('clients', ['email' => 'sinacceso@test.com', 'user_id' => null]);
        $this->assertDatabaseMissing('users', ['email' => 'sinacceso@test.com']);
    }

    public function test_a_staff_email_is_never_turned_into_a_client_login(): void
    {
        // El correo del administrador como correo del cliente no debe darle
        // a esa cuenta el portal de otra persona.
        Livewire::test(CreateClient::class)
            ->fillForm($this->form([
                'email' => $this->admin->email,
                'create_portal_access' => true,
                'portal_password' => 'Secreto-Fuerte#2026',
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertNull(Client::where('email', $this->admin->email)->first()->user_id);
        $this->assertFalse($this->admin->fresh()->hasRole('Cliente'));
    }

    public function test_hosting_can_be_added_from_the_client_record(): void
    {
        $client = Client::create($this->form());
        $service = $client->services()->create([
            'name' => 'Hosting Emprende', 'price' => 180, 'billing_cycle' => 'anual', 'status' => 'activo',
        ]);

        Livewire::test(HostingsRelationManager::class, ['ownerRecord' => $client, 'pageClass' => EditClient::class])
            ->callTableAction('create', data: [
                'service_id' => $service->id,
                'plan' => 'Emprende',
                'status' => 'activo',
                'server' => 'srv-lima-01',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(1, $client->hostings()->count());
        $this->assertSame($service->id, $client->hostings()->first()->service_id);
        // Y el cliente lo ve en el detalle del servicio.
        $this->assertNotNull($service->fresh()->hosting);
    }
}
