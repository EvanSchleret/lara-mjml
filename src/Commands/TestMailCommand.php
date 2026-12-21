<?php

namespace EvanSchleret\LaraMjml\Commands;

use EvanSchleret\LaraMjml\LaraMjml;
use EvanSchleret\LaraMjml\Testing\CheckFailed;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Facades\File;
use Illuminate\View\ViewException;
use JsonException;
use Spatie\Mjml\Exceptions\CouldNotConvertMjml;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class TestMailCommand extends Command
{
    protected $signature = 'laramjml:test {view?} {--scenario=} {--locale=*} {--record : Create missing HTML references} {--format=console : console, github, json or junit}';

    protected $description = 'Render and check local MJML mail scenarios without delivery';

    public function handle(): int
    {
        $format = $this->option('format');
        if (! in_array($format, ['console', 'github', 'json', 'junit'], true)) {
            $this->error('Unknown report format');

            return self::INVALID;
        }
        $root = resource_path('mail/scenarios');
        $rows = [];
        foreach (File::isDirectory($root) ? File::allFiles($root) : [] as $file) {
            if ($file->getExtension() !== 'json') {
                continue;
            }
            $view = str_replace(DIRECTORY_SEPARATOR, '.', $file->getRelativePath());
            $scenario = $file->getBasename('.json');
            if (($this->argument('view') !== null && $this->argument('view') !== $view) || ($this->option('scenario') !== null && $this->option('scenario') !== $scenario)) {
                continue;
            }
            foreach (array_unique($this->option('locale') ?: [app()->getLocale()]) as $locale) {
                $row = ['view' => $view, 'scenario' => $scenario, 'locale' => $locale, 'file' => 'resources/mail/scenarios/'.$file->getRelativePathname()];
                try {
                    if (str_contains($file->getRelativePath(), '.') || $file->isLink()) {
                        throw new CheckFailed('Use a regular fixture in nested view directories');
                    }
                    $rows[] = $row + LaraMjml::test($view)->scenario($scenario)->locale($locale)->run($this->option('record')) + ['status' => 'passed'];
                } catch (Throwable $e) {
                    $rows[] = $row + ['status' => 'failed', 'error' => match (true) {
                        $e instanceof JsonException => 'Invalid JSON',
                        $e instanceof ViewException => 'Blade rendering failed',
                        $e instanceof CouldNotConvertMjml => 'Invalid MJML',
                        $e instanceof FileNotFoundException => 'Missing local file',
                        $e instanceof CheckFailed => $e->getMessage(),
                        default => 'Scenario or compilation failed (check view, fixture, assets and MJML)',
                    }];
                }
            }
        }
        if (! $rows) {
            $rows[] = ['status' => 'failed', 'view' => 'suite', 'scenario' => 'discovery', 'locale' => '', 'file' => 'resources/mail/scenarios', 'error' => 'No matching scenarios'];
        }
        $failed = count(array_filter($rows, fn ($r) => isset($r['error'])));
        $report = ['version' => 1, 'tests' => count($rows), 'failures' => $failed, 'results' => $rows];
        $this->output->writeln($this->report($format, $report), OutputInterface::OUTPUT_RAW);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function report(string $format, array $report): string
    {
        if ($format === 'json') {
            return json_encode($report, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
        }
        $lines = [];
        $escape = fn ($s) => strtr($s, ['%' => '%25', "\r" => '%0D', "\n" => '%0A', ':' => '%3A', ',' => '%2C']);
        $xml = fn ($s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
        foreach ($report['results'] as $row) {
            $name = $row['view'].' / '.$row['scenario'].' / '.$row['locale'];
            $issue = $row['error'] ?? null;
            if ($format === 'junit') {
                $lines[] = '<testcase classname="LaraMJML" name="'.$xml($name).'">'.($issue ? '<failure message="'.$xml($issue).'"/>' : '').'</testcase>';
            } elseif ($format === 'github' && $issue) {
                $lines[] = '::error file='.$escape($row['file']).',title=LaraMJML::'.$escape($name.' - '.$issue);
            } else {
                $lines[] = ($issue ? 'FAIL ' : 'PASS ').$escape($name).($issue ? ' - '.$escape($issue) : '');
            }
        }
        if ($format === 'junit') {
            return '<testsuite name="LaraMJML" tests="'.$report['tests'].'" failures="'.$report['failures'].'">'.implode("\n", $lines).'</testsuite>';
        }
        $lines[] = $report['tests'].' tests, '.$report['failures'].' failed';

        return implode("\n", $lines);
    }
}
