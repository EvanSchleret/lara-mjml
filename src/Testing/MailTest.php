<?php

namespace EvanSchleret\LaraMjml\Testing;

use EvanSchleret\LaraMjml\Support\CommandViewFactory;
use EvanSchleret\LaraMjml\Views\Engines\MJMLEngine;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use PHPUnit\Framework\Assert;
use Symfony\Component\Mime\Email;

final class MailTest
{
    private bool $runningSuite = false;

    private ?Email $email = null;

    private array $data = [];

    private string $name = 'default';

    private string $locale;

    private array $options;

    public function __construct(private string $view, private ?Mailable $mail = null)
    {
        if (! $mail && ! preg_match('/^[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)*$/D', $view)) {
            throw new CheckFailed('Invalid view name');
        }
        $this->locale(app()->getLocale());
        $this->options = config('laramjml.testing', [])[$view] ?? [];
    }

    public function scenario(string $name): self
    {
        if ($this->mail || ! preg_match('/^[a-zA-Z0-9_-]+$/D', $name)) {
            throw new CheckFailed('Invalid scenario');
        }
        $path = resource_path('mail/scenarios/'.str_replace('.', '/', $this->view).'/'.$name.'.json');
        $raw = File::get($path);
        $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if (! str_starts_with(ltrim($raw), '{') || array_key_exists('__env', $data)) {
            throw new CheckFailed('Expected a JSON object without reserved Blade keys');
        }
        $this->name = $name;
        $this->data = $data;
        $this->email = null;

        return $this;
    }

    public function locale(string $locale): self
    {
        if (! preg_match('/^[a-zA-Z0-9_-]+$/D', $locale)) {
            throw new CheckFailed('Invalid locale');
        }
        $this->locale = $locale;
        $this->email = null;

        return $this;
    }

    private function check(bool $ok, string $message): self
    {
        if (! $this->runningSuite && class_exists(Assert::class)) {
            Assert::assertTrue($ok, $message);
        } elseif (! $ok) {
            throw new CheckFailed($message);
        }

        return $this;
    }

    public function assertValidContract(): self
    {
        $rules = $this->options['rules'] ?? [];
        $this->check($rules !== [], 'Missing validation rules');
        $validator = Validator::make($this->data, $rules);

        return $this->check($validator->passes(), 'Contract validation failed');
    }

    private function render(): Email
    {
        if ($this->email) {
            return $this->email;
        }
        $previous = app()->getLocale();
        try {
            app()->setLocale($this->locale);
            if ($this->mail) {
                $mailer = new Mailer('laramjml-test', app('view'), new ArrayTransport);
                $mailer->alwaysFrom('sender@example.test');
                $mailer->alwaysTo('preview@example.test');
                $mail = clone $this->mail;

                return $this->email = $mail->locale($this->locale)->send($mailer)->getOriginalMessage();
            }
            $factory = CommandViewFactory::forBlade();
            $path = $factory->getFinder()->find($this->view);
            $config = clone app('config');
            $config->set('laramjml.options.validationLevel', 'strict');
            $config->set('laramjml.options.filePath', $path);
            $engine = new MJMLEngine($factory->getEngineResolver()->resolve('blade'), $config);
            $html = (new View($factory, $engine, $this->view, $path, $this->data))->render();
            $email = (new Email)->from('sender@example.test')->to('preview@example.test')->html($html);
            if (isset($this->options['text'])) {
                $email->text($factory->make($this->options['text'], $this->data)->render());
            }
            foreach ($this->options['inline'] ?? [] as $cid => $path) {
                $email->embed(File::get(resource_path($path)), $cid, File::mimeType(resource_path($path)));
            }

            return $this->email = $email;
        } finally {
            app()->setLocale($previous);
        }
    }

    public function html(): string
    {
        return (string) $this->render()->getHtmlBody();
    }

    public function assertRenders(): self
    {
        return $this->check(trim($this->html()) !== '', 'Empty HTML');
    }

    public function assertNoMissingVariables(): self
    {
        return $this->check(! preg_match('/{{.*?}}|{!!.*?!!}/s', $this->html().$this->render()->getTextBody()), 'Unresolved expression');
    }

    public function assertHasPlainText(): self
    {
        return $this->check(trim((string) $this->render()->getTextBody()) !== '', 'Missing plain text');
    }

    public function assertHasInlineImage(string $cid): self
    {
        foreach ($this->render()->getAttachments() as $part) {
            if ($part->getDisposition() === 'inline' && $part->getMediaType() === 'image' && in_array($cid, [$part->getFilename(), $part->getContentId()], true) && preg_match('~cid:'.preg_quote($cid, '~').'(?=["\x27\s)])~', $this->html())) {
                return $this->check($part->getBody() !== '', 'Empty image');
            }
        }

        return $this->check(false, 'Missing inline image');
    }

    public function assertValidMime(): self
    {
        $message = $this->render();
        $message->ensureValidity();
        $mime = $message->toString();
        $this->check(str_contains($mime, 'Content-Type: text/html'), 'Missing MIME HTML part');
        if ($message->getTextBody() !== null) {
            $this->check(str_contains($mime, 'Content-Type: text/plain'), 'Missing MIME text part');
        }

        return $this->check(str_contains($mime, "\r\n\r\n"), 'Invalid MIME structure');
    }

    public function assertMatchesSnapshot(): self
    {
        $this->check(File::isFile($this->snapshotPath()), 'Missing HTML snapshot');

        return $this->check(File::get($this->snapshotPath()) === $this->html(), 'HTML snapshot mismatch');
    }

    private function snapshotPath(): string
    {
        $this->check(! str_contains($this->view, "\0"), 'Use a named Mailable for snapshots');

        return base_path('tests/__snapshots__/laramjml/'.str_replace(['.', '\\'], '/', $this->view).'/'.$this->name.'.'.$this->locale.'.html');
    }

    public function run(bool $record = false): array
    {
        $suite = clone $this;
        $suite->runningSuite = true;

        return $suite->evaluate($record);
    }

    private function evaluate(bool $record): array
    {
        if (isset($this->options['rules'])) {
            $this->assertValidContract();
        }
        $this->assertRenders()->assertNoMissingVariables();
        if (isset($this->options['text']) || $this->mail) {
            $this->assertHasPlainText();
        }
        preg_match_all('~(?:src|background)\s*=\s*[\x27"]?cid:([^"\x27\s)<>]+)~i', $this->html(), $matches);
        foreach (array_unique([...array_keys($this->options['inline'] ?? []), ...$matches[1]]) as $cid) {
            $this->assertHasInlineImage($cid);
        }
        foreach ($this->options['contains'][$this->name] ?? [] as $expected) {
            $this->check(str_contains($this->html(), $expected), 'Missing expected content');
        }
        if ($this->options['require_alt'] ?? false) {
            $this->check(! preg_match('~<img\b(?![^>]*\salt\s*=)~i', $this->html()), 'Image missing alt attribute');
        }
        foreach ($this->options['forbidden'] ?? [] as $fragment) {
            $this->check(! str_contains($this->html(), $fragment), 'Forbidden content detected');
        }
        $this->assertValidMime();
        $htmlBytes = strlen($this->html());
        $mimeBytes = strlen($this->render()->toString());
        $this->check($htmlBytes <= ($this->options['max_html_bytes'] ?? PHP_INT_MAX), 'HTML too large');
        $this->check($mimeBytes <= ($this->options['max_mime_bytes'] ?? PHP_INT_MAX), 'Message too large');
        $path = $this->snapshotPath();
        if ($record && ! File::exists($path)) {
            File::ensureDirectoryExists(dirname($path));
            $stream = fopen($path, 'xb');
            try {
                $this->check(fwrite($stream, $this->html()) === $htmlBytes, 'Cannot record snapshot');
            } finally {
                fclose($stream);
            }
        }
        if ($record || ($this->options['snapshot'] ?? false) || File::exists($path)) {
            $this->assertMatchesSnapshot();
        }

        return ['html_bytes' => $htmlBytes, 'mime_bytes' => $mimeBytes, 'skipped' => array_keys(array_filter([
            'contract' => ! isset($this->options['rules']),
            'text' => ! isset($this->options['text']) && ! $this->mail,
            'snapshot' => ! File::exists($path),
            'image_alt' => ! ($this->options['require_alt'] ?? false),
        ]))];
    }
}
