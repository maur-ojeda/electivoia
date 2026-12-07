<?php

namespace App\Mailer;

use Psr\Container\ContainerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Defers building the mailer transport until someone actually sends.
 *
 * Why: the transport parses MAILER_DSN when it is constructed, and the mailer is
 * injected into controllers and services that are built on nearly every request.
 * A malformed DSN therefore returned 500 on pages that never send email -- it
 * took the whole site down over a typo in one environment variable (see
 * odd/tasks/hu-inf02-resend-entrega.md, L11 and L12).
 *
 * With this wrapper the parse cost and the parse failure belong to the send
 * call. A broken DSN still fails loudly and is logged by the caller that sends
 * (MagicLinkController and NotificationService both catch and log), but it can
 * no longer break pages that merely depend on the mailer.
 */
final class LazyMailer implements MailerInterface
{
    public function __construct(private ContainerInterface $mailer)
    {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        $this->mailer->get(MailerInterface::class)->send($message, $envelope);
    }
}
