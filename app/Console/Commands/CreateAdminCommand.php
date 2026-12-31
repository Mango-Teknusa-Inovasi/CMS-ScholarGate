<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class CreateAdminCommand extends Command
{
    protected $signature = 'scholargate:admin
        {email? : Email admin}
        {password? : Password admin (disarankan dikosongkan agar diminta secara tersembunyi)}
        {name=Admin Scholargate : Nama admin}';

    protected $description = 'Buat atau reset password akun admin CMS';

    public function handle(): int
    {
        $email = (string) ($this->argument('email') ?: $this->ask('Email admin'));
        $password = (string) ($this->argument('password') ?: $this->secret('Password admin (minimal 10 karakter)'));
        $name = (string) $this->argument('name');

        if ($email === '' || strlen($password) < 10) {
            $this->components->error('Email wajib diisi dan password minimal 10 karakter.');

            return self::FAILURE;
        }

        $user = User::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => $password,
                'role' => 'admin',
            ]
        );

        $user->tokens()->delete();

        $this->components->info('Akun Admin CMS berhasil dibuat / di-reset:');
        $this->line('  Email    : '.$user->email);
        $this->line('  Role     : '.$user->role);
        $this->line('  ID       : '.$user->id);

        return self::SUCCESS;
    }
}
