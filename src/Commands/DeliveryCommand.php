<?php

namespace EvanSchleret\LaraMjml\Commands;

use EvanSchleret\LaraMjml\Library\DeliveryLink;
use Illuminate\Console\Command;
use Throwable;

final class DeliveryCommand extends Command
{
    protected $signature = 'laramjml:delivery {url} {--forget : Clear this cached archive} {--json}';

    protected $description = 'Check or clear one local delivery without contacting Studio';

    public function handle(): int
    {
        try {
            $url = $this->argument('url');
            if ($this->option('forget')) {
                DeliveryLink::forget($url);
                $status = 'cleared';
            } else {
                $status = DeliveryLink::ready($url) ? 'ready' : 'missing';
            }
        } catch (Throwable) {
            $status = 'error';
        }

        $this->line($this->option('json') ? json_encode(compact('status'), JSON_THROW_ON_ERROR) : 'Local delivery: '.$status);

        return match ($status) {
            'error' => self::FAILURE,
            'missing' => 2,
            default => self::SUCCESS,
        };
    }
}
