<?php
declare(strict_types=1);

namespace Adashe\Notifications;

use Adashe\Infrastructure\Security\Random;
use Closure;

/**
 * Backend API-First PRD §2.4 — default email adapter: native PHP mail() with
 * inline-HTML templates.
 *
 * $transport defaults to mail(); tests inject a capturing double
 * (PRD §7: "test double that captures the HTML and headers").
 * Header injection is blocked: the recipient must be a single valid address
 * and CR/LF are stripped from every header value.
 */
final class PhpMailAdapter implements NotificationAdapterInterface
{
    /** @var Closure(string $to, string $subject, string $html, string $headers):bool */
    private Closure $transport;

    public function __construct(
        private readonly TemplateRenderer $renderer,
        private readonly bool $enabled,
        private readonly string $from,
        private readonly string $replyTo,
        ?Closure $transport = null,
    ) {
        $this->transport = $transport ?? static fn(string $to, string $subject, string $html, string $headers): bool
            => mail($to, $subject, $html, $headers);
    }

    public function channel(): string
    {
        return 'email';
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function send(NotificationMessage $message): NotificationResult
    {
        $to = trim($message->to);
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\r\n,;]/', $to)) {
            throw new NotificationException('Invalid email recipient.');
        }

        $html = $this->renderer->render($message->templateKey, $message->templateData, 'email');
        $messageId = '<' . Random::uuid() . '@digitaladashe>';

        $headers = [
            'MIME-Version: 1.0',
            'Content-type: text/html; charset=UTF-8',
            'From: ' . self::clean($this->from),
            'Reply-To: ' . self::clean($this->replyTo),
            'Message-ID: ' . $messageId,
            'X-Mailer: DigitalAdashe/1.0',
        ];
        $subject = mb_encode_mimeheader(self::clean($message->subject ?? 'Digital Adashe Notification'), 'UTF-8', 'B', "\r\n");

        $ok = ($this->transport)($to, $subject, $html, implode("\r\n", $headers));

        return new NotificationResult(
            success: $ok,
            channel: 'email',
            providerMessageId: $ok ? $messageId : null,
            error: $ok ? null : 'mail() returned false',
        );
    }

    private static function clean(string $value): string
    {
        return trim(str_replace(["\r", "\n", "\0"], '', $value));
    }
}
