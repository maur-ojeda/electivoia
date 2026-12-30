<?php

namespace App\Tests\Unit\EventListener;

use App\EventListener\SkipReservedRecipientsListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

class SkipReservedRecipientsListenerTest extends TestCase
{
    #[DataProvider('recipients')]
    public function testOnlyRealDomainsReachTheTransport(string $to, int $expected): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(MessageEvent::class, new SkipReservedRecipientsListener(new NullLogger()));

        $transport = new class($dispatcher) extends AbstractTransport {
            public int $delivered = 0;

            protected function doSend(SentMessage $message): void
            {
                ++$this->delivered;
            }

            public function __toString(): string
            {
                return 'spy://';
            }
        };

        (new Mailer($transport))->send(
            (new Email())->from('noreply@electivoia.mojeda.site')->to($to)->subject('x')->text('x'),
        );

        $this->assertSame($expected, $transport->delivered);
    }

    /** @return iterable<string, array{string, int}> */
    public static function recipients(): iterable
    {
        yield 'seed account' => ['alumno@electivoia.test', 0];
        yield 'uppercase' => ['ALUMNO@ELECTIVOIA.TEST', 0];
        yield 'invalid tld' => ['a@colegio.invalid', 0];
        yield 'example.com' => ['a@example.com', 0];
        yield 'real address' => ['apoderado@gmail.com', 1];
        yield 'looks like test' => ['a@colegio-test.cl', 1];
        yield 'looks like example' => ['a@myexample.com', 1];
    }
}
