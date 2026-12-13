<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Packing\Services\PackingRetention;
use Illuminate\Console\Command;

/**
 * Closes packings left open, marks evidence that never came, and removes
 * evidence past its keeping time (never while a complaint is open).
 */
class PackingTidyCommand extends Command
{
    protected $signature = 'packing:tidy';

    protected $description = 'Close stale packings, mark overdue evidence, and remove expired packing evidence';

    public function handle(PackingRetention $retention): int
    {
        $done = $retention->run();
        $this->info(sprintf('Closed %d open packing(s); %d overdue; removed evidence of %d packing(s); dropped %d stale upload(s).', $done['closed'], $done['overdue'], $done['purged'], $done['uploads']));

        return self::SUCCESS;
    }
}
