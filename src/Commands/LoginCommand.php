<?php

namespace EvanSchleret\LaraMjml\Commands;

use EvanSchleret\LaraMjml\Library\DeliveryLink;
use Illuminate\Console\Command;
use Throwable;

final class LoginCommand extends Command
{
    protected $signature = 'laramjml:login {url}';

    protected $description = 'Authorize a single Studio archive for import';

    public function handle(): int
    {
        try {
            $url = $this->argument('url');
            DeliveryLink::validate($url);
            DeliveryLink::login($url, (string) $this->secret('Single-use delivery code', false));
            $this->info('Archive validated. Import this link within ten minutes.');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Unable to prepare delivery. Check the link, code, runtime, app key and cache.');

            return self::FAILURE;
        }
    }
}
