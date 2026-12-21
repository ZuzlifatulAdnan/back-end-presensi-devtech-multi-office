<?php

namespace App\Console\Commands;

use App\Models\Attendance;
use App\Models\Leave;
use App\Support\PrivateMedia;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PrivatizeMedia extends Command
{
    /**
     * @var string
     */
    protected $signature = 'media:privatize {--dry-run : Hitung file tanpa memindahkannya}';

    /**
     * @var string
     */
    protected $description = 'Pindahkan foto absensi dan lampiran cuti dari disk publik ke disk privat';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $moved = 0;
        $missing = 0;

        foreach ($this->mediaPaths() as $path) {
            if (Storage::disk(PrivateMedia::DISK)->exists($path)) {
                continue;
            }

            if (! Storage::disk('public')->exists($path)) {
                $missing++;

                continue;
            }

            if (! $dryRun) {
                Storage::disk(PrivateMedia::DISK)->writeStream($path, Storage::disk('public')->readStream($path));
                Storage::disk('public')->delete($path);
            }

            $moved++;
        }

        $this->info(($dryRun ? 'Akan dipindahkan: ' : 'Dipindahkan: ').$moved.' file.');

        if ($missing > 0) {
            $this->warn('Tidak ditemukan di disk publik: '.$missing.' file.');
        }

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, string>
     */
    private function mediaPaths(): Collection
    {
        $attendancePaths = Attendance::query()
            ->get(['photo_in', 'photo_out'])
            ->flatMap(fn (Attendance $attendance): array => [$attendance->photo_in, $attendance->photo_out]);

        $leavePaths = Leave::query()
            ->whereNotNull('attachment_url')
            ->pluck('attachment_url');

        return $attendancePaths
            ->merge($leavePaths)
            ->filter(fn (?string $path): bool => filled($path) && ! Str::startsWith($path, ['http://', 'https://']))
            ->unique()
            ->values();
    }
}
