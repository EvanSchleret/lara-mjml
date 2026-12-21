<?php

namespace EvanSchleret\LaraMjml;

use EvanSchleret\LaraMjml\Testing\MailTest;
use Illuminate\Mail\Mailable;

final class LaraMjml
{
    public static function test(string $view): MailTest
    {
        return new MailTest($view);
    }

    public static function mailable(Mailable $mail): MailTest
    {
        return new MailTest($mail::class, $mail);
    }
}
