<?php

namespace EvanSchleret\LaraMjml\Commands;

use EvanSchleret\LaraMjml\Library\DeliveryLink;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Throwable;

final class LoginCommand extends Command
{
    protected $signature = 'laramjml:login {url} {--code-stdin : Read one delivery code from a pipe} {--json : Return a machine-readable result without prompting}';

    protected $description = 'Authorize a single Studio archive for import';

    public function handle(): int
    {
        $json = $this->option('json');
        if ($json && ! $this->option('code-stdin')) {
            $this->line('{"ready":false,"error":"code_stdin_required"}');

            return self::FAILURE;
        }
        try {
            $url = $this->argument('url');
            DeliveryLink::validate($url);
            if ($this->option('code-stdin')) {
                $stream = $this->input instanceof StreamableInputInterface ? $this->input->getStream() : null;
                $stream ??= STDIN;
                if (stream_isatty($stream)) {
                    if ($json) {
                        $this->line('{"ready":false,"error":"pipe_required"}');

                        return self::FAILURE;
                    }
                    $this->error('Pipe a code or omit --code-stdin for the hidden prompt.');

                    return self::FAILURE;
                }
                $code = rtrim((string) fgets($stream, 68), "\r\n");
            } else {
                $code = (string) $this->secret('Single-use delivery code', false);
            }
            DeliveryLink::login($url, $code);
            if ($json) {
                $this->line('{"ready":true,"ttl_seconds":600}');
            } else {
                $this->info('Archive validated. Import this link within ten minutes.');
            }

            return self::SUCCESS;
        } catch (Throwable) {
            if ($json) {
                $this->line('{"ready":false,"error":"delivery_unavailable"}');
            } else {
                $this->error('Unable to prepare delivery. Check the link, code, runtime, app key and cache.');
            }

            return self::FAILURE;
        }
    }
}
