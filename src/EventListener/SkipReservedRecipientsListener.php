<?php

namespace App\EventListener;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Address;

/**
 * Drops mail addressed only to reserved domains (RFC 2606) before it reaches
 * the provider.
 *
 * Why: the seed accounts use @electivoia.test. With a real provider each of
 * those sends fails or bounces, which hurts the domain reputation and spends
 * the daily quota. Production only: in dev Mailpit should show everything.
 *
 * Every message the app sends has a single recipient, so a mix of real and
 * reserved addresses is left untouched.
 */
#[When(env: 'prod')]
#[AsEventListener]
final class SkipReservedRecipientsListener
{
    private const RESERVED = '/(\.(test|example|invalid|localhost)|[@.]example\.(com|net|org))$/i';

    public function __construct(private LoggerInterface $logger)
    {
    }

    public function __invoke(MessageEvent $event): void
    {
        $recipients = $event->getEnvelope()->getRecipients();
        $real = array_filter(
            $recipients,
            static fn (Address $address): bool => !preg_match(self::RESERVED, $address->getAddress()),
        );

        if ([] === $real) {
            $this->logger->info('Correo omitido: destinatario en un dominio reservado.');
            $event->reject();
        }
    }
}
