<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ResetForFreshTestingCommand extends Command
{
    protected $signature = 'talentsync:reset-fresh {--force : Confirm irreversible wipe of operational data}';

    protected $description = 'Reset all TalentSync user/operational tables while preserving master roles and the admin account.';

    public function handle(): int
    {
        if (! $this->option('force')) {
            $this->error('Refusing to run without --force.');

            return self::FAILURE;
        }

        $preserveTables = [
            'migrations',
            'roles',
            'users',
            'role_user',
        ];

        $driver = DB::getDriverName();
        $tables = $this->listTables($driver);

        $this->setForeignKeys($driver, false);

        try {
            foreach ($tables as $table) {
                if (in_array($table, $preserveTables, true)) {
                    continue;
                }
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete();
                    if ($driver === 'mysql') {
                        DB::statement("ALTER TABLE `{$table}` AUTO_INCREMENT = 1");
                    }
                }
            }

            // Ensure all 4 master roles exist
            Role::firstOrCreate(['name' => 'student'], ['description' => 'Mahasiswa']);
            Role::firstOrCreate(['name' => 'msme'], ['description' => 'Mitra UMKM']);
            Role::firstOrCreate(['name' => 'mentor'], ['description' => 'Mentor']);
            $adminRole = Role::firstOrCreate(['name' => 'admin'], ['description' => 'Administrator Ekosistem']);

            // Keep ONLY admin@talentsync.id (or recreate if missing)
            $admin = User::where('email', 'admin@talentsync.id')->first();
            if (! $admin) {
                $admin = User::create([
                    'name' => 'Admin TalentSync',
                    'email' => 'admin@talentsync.id',
                    'password' => 'password123',
                    'role_id' => $adminRole->id,
                ]);
            } else {
                $admin->update([
                    'role_id' => $adminRole->id,
                    'suspended_at' => null,
                    'suspended_reason' => null,
                ]);
            }

            // Delete all non-admin users & their role_user pivot rows
            DB::table('role_user')->where('user_id', '!=', $admin->id)->delete();
            DB::table('users')->where('id', '!=', $admin->id)->delete();
            $admin->roles()->sync([$adminRole->id]);
        } finally {
            $this->setForeignKeys($driver, true);
        }

        $userCount = DB::table('users')->count();
        $roleCount = DB::table('roles')->count();
        $this->info("Fresh reset complete: users={$userCount} (admin@talentsync.id preserved), roles={$roleCount}, all operational tables cleared.");

        return self::SUCCESS;
    }

    private function listTables(string $driver): array
    {
        if ($driver === 'mysql') {
            $rows = DB::select('SHOW TABLES');

            return array_values(array_map(fn ($r) => (string) array_values((array) $r)[0], $rows));
        }

        if ($driver === 'sqlite') {
            $rows = DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");

            return array_values(array_map(fn ($r) => (string) $r->name, $rows));
        }

        return [];
    }

    private function setForeignKeys(string $driver, bool $enabled): void
    {
        if ($driver === 'mysql') {
            DB::statement('SET FOREIGN_KEY_CHECKS='.($enabled ? '1' : '0'));
        } elseif ($driver === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = '.($enabled ? 'ON' : 'OFF'));
        }
    }
}
