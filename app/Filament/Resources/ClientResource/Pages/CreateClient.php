<?php

namespace App\Filament\Resources\ClientResource\Pages;

use App\Filament\Resources\ClientResource;
use App\Models\User;
use App\Support\Credentials;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Hash;

class CreateClient extends CreateRecord
{
    protected static string $resource = ClientResource::class;

    /**
     * Crea el usuario de acceso al portal junto con el cliente.
     *
     * Los dos campos (`create_portal_access`, `portal_password`) no son
     * columnas de `clients`: se leen del estado del formulario.
     */
    protected function afterCreate(): void
    {
        $state = $this->data;

        if (empty($state['create_portal_access'])) {
            return;
        }

        $record = $this->record;

        if ($record->user_id) {
            return;
        }

        // Si ya existe un usuario con ese correo se vincula en vez de duplicar;
        // su contraseña no se toca, podría ser de otra persona.
        $existing = User::where('email', $record->email)->first();

        if ($existing) {
            // Un usuario del equipo nunca se convierte en cliente por tener
            // el mismo correo: eso le abriría el portal de otra persona.
            if ($existing->hasAnyRole(['Administrador', 'Soporte', 'Ventas', 'Facturación']) || $existing->client()->exists()) {
                Notification::make()
                    ->title('Cliente creado sin acceso al portal')
                    ->body("{$record->email} ya pertenece a otra cuenta. Usa «Dar acceso al portal» con un correo distinto.")
                    ->warning()->persistent()->send();

                return;
            }

            $existing->assignRole('Cliente');
            $record->update(['user_id' => $existing->id]);

            Notification::make()
                ->title('Acceso vinculado')
                ->body("Ya existía un usuario con {$record->email}; se vinculó a este cliente y conserva su contraseña.")
                ->warning()->persistent()->send();

            return;
        }

        $password = ($state['portal_password'] ?? null) ?: Credentials::password();

        $user = User::create([
            'name' => $record->name,
            'email' => $record->email,
            'password' => Hash::make($password),
            'password_changed_at' => now(),
        ]);
        $user->assignRole('Cliente');
        $record->update(['user_id' => $user->id]);

        Notification::make()
            ->title('Cliente y acceso creados')
            ->body("{$record->email} ya puede entrar en ".url('/client/login'))
            ->success()->persistent()->send();
    }
}
