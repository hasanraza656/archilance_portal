<?php

namespace App\Mail\Transport;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;

/**
 * Sends through PHP's built-in mail() - the server's own mail system - with no account, password or subscription.
 *
 * It is the SECOND choice in the "resilient" mailer (see config/mail.php): used only when the main SMTP (Microsoft 365)
 * refuses or cannot be reached, so features that send email keep working instead of ending in a server error.
 * Attachments, HTML + text parts and calendar files (.ics) are kept, because the original MIME message is passed on as is.
 *
 * `$sender` is the function that really sends (mail() by default); tests replace it.
 */
class PhpMailTransport extends AbstractTransport
{
    /** @var callable */
    private $sender;

    public function __construct(?callable $sender = null)
    {
        parent::__construct();
        $this->sender = $sender ?? 'mail';
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        $email = MessageConverter::toEmail($original);

        $recipients = array_map(fn ($a) => $a->getAddress(), $message->getEnvelope()->getRecipients());
        if (!$recipients) {
            throw new TransportException('No recipient to send the email to.');
        }

        $subject = (string) $email->getSubject();
        $encodedSubject = preg_match('/[^\x20-\x7E]/', $subject) ? mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n") : $subject;

        // mail() adds the To and Subject lines itself, so they must not also be in the headers we pass.
        $headers = clone $original->getPreparedHeaders();
        $headers->remove('To');
        $headers->remove('Subject');
        $headerText = rtrim($headers->toString(), "\r\n");
        $body = $original->getBody()->bodyToString();

        $from = $message->getEnvelope()->getSender()->getAddress();
        $extra = filter_var($from, FILTER_VALIDATE_EMAIL) ? '-f' . $from : '';

        $ok = ($this->sender)(implode(', ', $recipients), $encodedSubject, $body, $headerText, $extra);
        if (!$ok && $extra !== '') {
            // some hosts refuse a custom envelope sender: try once more without it
            $ok = ($this->sender)(implode(', ', $recipients), $encodedSubject, $body, $headerText, '');
        }
        if (!$ok) {
            throw new TransportException('PHP mail() could not hand the email over to the server\'s mail system.');
        }

        Log::warning('Mail: the main SMTP was not available, so this email was sent with PHP mail() instead.', ['to' => $recipients, 'subject' => $subject]);
    }

    public function __toString(): string
    {
        return 'phpmail://default';
    }
}
