<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class PruneLogFiles extends Command
{
    public const COMMAND = 'cenowiec:prune-log-files';

    protected $signature = self::COMMAND.' {--dry-run : Pokaż zakres porządkowania bez usuwania plików}';

    protected $description = 'Usuwa pliki dziennika Laravel starsze niż okres retencji z .env';

    public function handle(): int
    {
        $days = (int) config('diagnostics.file_retention_days');
        if ($days < 1) {
            $this->error('Ustaw LOG_DAILY_DAYS na dodatnią liczbę dni.');
            return self::FAILURE;
        }

        $directory = storage_path('logs');
        $cutoff = now()->subDays($days)->getTimestamp();
        $count = $bytes = 0;
        $failed = false;
        foreach (File::isDirectory($directory) ? File::files($directory) : [] as $file) {
            // Only direct, regular Laravel log files; preserve links and other files.
            if ($file->isLink() || ! $file->isFile()
                || ! preg_match('/\Alaravel(?:-\d{4}-\d{2}-\d{2})?\.log\z/', $file->getFilename())
                || $file->getMTime() >= $cutoff) {
                continue;
            }
            $size = $file->getSize();
            if (! $this->option('dry-run') && ! File::delete($file->getPathname())) {
                $this->error('Nie udało się usunąć pliku dziennika: '.$file->getFilename());
                $failed = true;
                continue;
            }
            $count++;
            $bytes += $size;
        }

        $this->info(($this->option('dry-run') ? 'Do usunięcia' : 'Usunięto').': '.$count.' plików dziennika, '.$bytes.' B. Retencja: '.$days.' dni.');
        if ($count > 0 && ! $this->option('dry-run')) {
            Log::info('Usunięto przeterminowane pliki dziennika.', ['event' => 'logs.files_pruned', 'files' => $count, 'bytes' => $bytes, 'retention_days' => $days]);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
