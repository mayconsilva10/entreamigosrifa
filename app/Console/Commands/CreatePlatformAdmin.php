<?php

namespace App\Console\Commands;

use App\Enums\PlatformRole;
use App\Models\PlatformAdmin;
use App\Services\PlatformAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Único jeito de criar o primeiro usuário da gestão (não há cadastro público).
 * Senha digitada em prompt oculto; vazia (ou --no-interaction) = senha forte gerada e mostrada uma única vez.
 */
class CreatePlatformAdmin extends Command
{
    private const MIN_PASSWORD_LENGTH = 12;

    protected $signature = 'platform:create-admin
                            {email : E-mail de acesso}
                            {--name= : Nome exibido (padrão: parte do e-mail antes do @)}
                            {--role=owner : Papel: owner, finance ou support}';

    protected $description = 'Cria um usuário da gestão da plataforma';

    public function handle(): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $name = trim((string) $this->option('name')) ?: Str::before($email, '@');
        $role = PlatformRole::tryFrom(Str::lower((string) $this->option('role')));

        $validator = Validator::make(['email' => $email], [
            'email' => ['required', 'email', 'max:255', Rule::unique(PlatformAdmin::class, 'email')],
        ]);

        if ($validator->fails()) {
            $this->components->error($validator->errors()->first('email'));

            return self::FAILURE;
        }

        if ($role === null) {
            $this->components->error('Papel inválido. Use: '.implode(', ', array_column(PlatformRole::cases(), 'value')).'.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('Senha (mínimo '.self::MIN_PASSWORD_LENGTH.' caracteres; vazio = gerar uma)');
        $generated = $password === '';

        if ($generated) {
            $password = Str::password(20);
        } elseif (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            $this->components->error('A senha precisa ter pelo menos '.self::MIN_PASSWORD_LENGTH.' caracteres.');

            return self::FAILURE;
        }

        $admin = PlatformAdmin::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'role' => $role,
        ]);

        PlatformAudit::record('admin.created', $admin, [
            'after' => ['email' => $admin->email, 'name' => $admin->name, 'role' => $role->value],
            'via' => 'console',
        ]);

        $this->components->info("Usuário {$admin->email} criado ({$role->value}).");

        if ($generated) {
            $this->components->warn('Senha gerada (mostrada só agora, guarde em local seguro):');
            $this->line($password);
        }

        return self::SUCCESS;
    }
}
