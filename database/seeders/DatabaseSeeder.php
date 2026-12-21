<?php

namespace Database\Seeders;

// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('DatabaseSeeder berisi akun dan data dummy; jangan dijalankan di production.');
        }

        $this->call([
            AppSettingSeeder::class,
            DepartemenSeeder::class,
            JabatanSeeder::class,
            ShiftKerjaSeeder::class,
            UserSeeder::class,
            CompanySeeder::class,

            // Leave management seeders
            LeaveTypeSeeder::class,
            LeaveTestingSeeder::class,

            // Other data seeders
            NoteSeeder::class,
            // QrAbsenSeeder::class,
            // PermissionSeeder::class,
            OvertimeSeeder::class,
            IndonesiaPublicHoliday2025Seeder::class,
            AttendanceSeeder::class,
        ]);
    }
}
