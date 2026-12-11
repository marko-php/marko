<?php

declare(strict_types=1);

namespace Marko\Mail\Smtp;

use Marko\Mail\Address;
use Marko\Mail\Attachment;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Exception\MessageException;
use Marko\Mail\Exception\TransportException;
use Marko\Mail\Exceptions\MessageException as SmtpMessageException;
use Marko\Mail\Message;
use Random\RandomException;

readonly class SmtpMailer implements MailerInterface
{
    public function __construct(
        private SmtpTransport $transport,
    ) {}

    /**
     * @throws MessageException|SmtpMessageException|TransportException|RandomException
     */
    public function send(
        Message $message,
    ): bool {
        $from = $message->from;
        $recipients = $this->getAllRecipients($message);

        // Validate recipients
        if ($recipients === []) {
            throw MessageException::noRecipients();
        }

        // Send envelope
        $this->transport->mailFrom($from->email);

        foreach ($recipients as $recipient) {
            $this->transport->rcptTo($recipient->email);
        }

        // Build and send message
        $rawMessage = $this->buildMessage($message);
        $this->transport->data($rawMessage);

        return true;
    }

    /**
     * @throws SmtpMessageException|TransportException
     */
    public function sendRaw(
        string $to,
        string $raw,
    ): bool {
        // Validate the recipient before anything reaches the socket, so a CR/LF or ">" cannot
        // smuggle extra SMTP commands or recipients into the envelope
        $recipient = new Address($to);

        // Extract sender from raw message
        $from = $this->extractFromAddress($raw);

        // Send envelope
        $this->transport->mailFrom($from);
        $this->transport->rcptTo($recipient->email);

        // Send raw message as-is
        $this->transport->data($raw);

        return true;
    }

    private function extractFromAddress(
        string $raw,
    ): string {
        // Prefer the angle-bracket address, so a display name (RFC 2047 encoded or not) is skipped
        if (preg_match('/^From:[^\r\n]*<([^<>\s]+@[^<>\s]+)>/mi', $raw, $matches)) {
            return $matches[1];
        }

        // Bare address without a display name
        if (preg_match('/^From:\s*([^<>\s]+@[^<>\s]+)/mi', $raw, $matches)) {
            return $matches[1];
        }

        // Default fallback
        return '';
    }

    /**
     * @return array<Address>
     */
    private function getAllRecipients(
        Message $message,
    ): array {
        return array_merge(
            $message->to,
            $message->cc,
            $message->bcc,
        );
    }

    /**
     * @throws SmtpMessageException|RandomException
     */
    private function buildMessage(
        Message $message,
    ): string {
        $html = $message->html;
        $text = $message->text;
        $attachments = $message->attachments;

        // Separate inline from regular attachments
        $regularAttachments = array_filter($attachments, fn (Attachment $a): bool => $a->contentId === null);
        $inlineAttachments = array_filter($attachments, fn (Attachment $a): bool => $a->contentId !== null);

        $hasRegularAttachments = $regularAttachments !== [];
        $hasInlineAttachments = $inlineAttachments !== [];
        $isAlternative = $html !== null
            && $text !== null;

        // Determine boundaries
        $mixedBoundary = $hasRegularAttachments ? $this->generateBoundary() : null;
        $relatedBoundary = $hasInlineAttachments ? $this->generateBoundary() : null;
        $alternativeBoundary = $isAlternative ? $this->generateBoundary() : null;

        $headers = $this->buildHeaders(
            $message,
            $hasRegularAttachments,
            $hasInlineAttachments,
            $isAlternative,
            $mixedBoundary,
            $relatedBoundary,
            $alternativeBoundary,
        );
        $body = $this->buildBody(
            $message,
            $regularAttachments,
            $inlineAttachments,
            $hasRegularAttachments,
            $hasInlineAttachments,
            $isAlternative,
            $mixedBoundary,
            $relatedBoundary,
            $alternativeBoundary,
        );

        // RFC 5322 section 2.1: an empty line separates the header section from the body
        return $headers . "\r\n\r\n" . $body;
    }

    /**
     * @throws SmtpMessageException
     */
    private function buildHeaders(
        Message $message,
        bool $hasRegularAttachments,
        bool $hasInlineAttachments,
        bool $isAlternative,
        ?string $mixedBoundary,
        ?string $relatedBoundary,
        ?string $alternativeBoundary,
    ): string {
        $headers = [];

        // From
        $from = $message->from;
        if ($from !== null) {
            $headers[] = 'From: ' . $this->formatAddress('From header', $from);
        }

        // To
        $toAddresses = $message->to;
        if ($toAddresses !== []) {
            $to = array_map(fn (Address $addr): string => $this->formatAddress('To header', $addr), $toAddresses);
            $headers[] = 'To: ' . implode(', ', $to);
        }

        // Cc
        $ccAddresses = $message->cc;
        if ($ccAddresses !== []) {
            $cc = array_map(fn (Address $addr): string => $this->formatAddress('Cc header', $addr), $ccAddresses);
            $headers[] = 'Cc: ' . implode(', ', $cc);
        }

        // Reply-To
        $replyTo = $message->replyTo;
        if ($replyTo !== null) {
            $headers[] = 'Reply-To: ' . $this->formatAddress('Reply-To header', $replyTo);
        }

        // Subject
        $subject = $message->subject;
        if ($subject !== null) {
            $headers[] = 'Subject: ' . $this->encodeHeader($subject);
        }

        // Priority
        $priority = $message->priority;
        if ($priority !== null) {
            $headers[] = 'X-Priority: ' . $priority;
        }

        // MIME Version
        $headers[] = 'MIME-Version: 1.0';

        // Content-Type depends on structure
        // Priority: mixed > related > alternative > single
        if (
            $hasRegularAttachments
            && $mixedBoundary !== null
        ) {
            $headers[] = "Content-Type: multipart/mixed; boundary=\"$mixedBoundary\"";
        } elseif (
            $hasInlineAttachments
            && $relatedBoundary !== null
        ) {
            $headers[] = "Content-Type: multipart/related; boundary=\"$relatedBoundary\"";
        } elseif (
            $isAlternative
            && $alternativeBoundary !== null
        ) {
            $headers[] = "Content-Type: multipart/alternative; boundary=\"$alternativeBoundary\"";
        } elseif ($message->html !== null) {
            $headers[] = 'Content-Type: text/html; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: quoted-printable';
        } else {
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: quoted-printable';
        }

        // Custom headers
        foreach ($message->headers as $name => $value) {
            $this->assertNoCrlf('header name', $name);
            $this->assertNoCrlf('header value', $value);
            $headers[] = "$name: $value";
        }

        return implode("\r\n", $headers);
    }

    /**
     * @param array<Attachment> $regularAttachments
     * @param array<Attachment> $inlineAttachments
     */
    private function buildBody(
        Message $message,
        array $regularAttachments,
        array $inlineAttachments,
        bool $hasRegularAttachments,
        bool $hasInlineAttachments,
        bool $isAlternative,
        ?string $mixedBoundary,
        ?string $relatedBoundary,
        ?string $alternativeBoundary,
    ): string {
        $html = $message->html;
        $text = $message->text;

        if (
            $hasRegularAttachments
            && $mixedBoundary !== null
        ) {
            return $this->buildMixedBody(
                $text,
                $html,
                $regularAttachments,
                $inlineAttachments,
                $mixedBoundary,
                $relatedBoundary,
                $alternativeBoundary,
            );
        }

        if (
            $hasInlineAttachments
            && $relatedBoundary !== null
        ) {
            return $this->buildRelatedBody($text, $html, $inlineAttachments, $relatedBoundary, $alternativeBoundary);
        }

        if (
            $isAlternative
            && $alternativeBoundary !== null
        ) {
            return $this->buildAlternativeBody($text, $html, $alternativeBoundary);
        }

        if ($html !== null) {
            return quoted_printable_encode($html);
        }

        if ($text !== null) {
            return quoted_printable_encode($text);
        }

        return '';
    }

    /**
     * @param array<Attachment> $regularAttachments
     * @param array<Attachment> $inlineAttachments
     */
    private function buildMixedBody(
        ?string $text,
        ?string $html,
        array $regularAttachments,
        array $inlineAttachments,
        string $mixedBoundary,
        ?string $relatedBoundary,
        ?string $alternativeBoundary,
    ): string {
        $body = [];
        $hasInlineAttachments = $inlineAttachments !== [];

        // Content part
        $body[] = "--$mixedBoundary";

        if (
            $hasInlineAttachments
            && $relatedBoundary !== null
        ) {
            // Nested related (for inline images)
            $body[] = "Content-Type: multipart/related; boundary=\"$relatedBoundary\"";
            $body[] = '';
            $body[] = $this->buildRelatedBody(
                $text,
                $html,
                $inlineAttachments,
                $relatedBoundary,
                $alternativeBoundary,
            );
        } elseif (
            $text !== null
            && $html !== null
            && $alternativeBoundary !== null
        ) {
            // Nested alternative
            $body[] = "Content-Type: multipart/alternative; boundary=\"$alternativeBoundary\"";
            $body[] = '';
            $body[] = $this->buildAlternativeBody($text, $html, $alternativeBoundary);
        } elseif ($html !== null) {
            $body[] = 'Content-Type: text/html; charset=UTF-8';
            $body[] = 'Content-Transfer-Encoding: quoted-printable';
            $body[] = '';
            $body[] = quoted_printable_encode($html);
        } elseif ($text !== null) {
            $body[] = 'Content-Type: text/plain; charset=UTF-8';
            $body[] = 'Content-Transfer-Encoding: quoted-printable';
            $body[] = '';
            $body[] = quoted_printable_encode($text);
        }

        // Regular attachments
        foreach ($regularAttachments as $attachment) {
            $body[] = "--$mixedBoundary";
            $body[] = "Content-Type: $attachment->mimeType";
            $body[] = 'Content-Transfer-Encoding: base64';
            $body[] = 'Content-Disposition: attachment; ' . $this->formatFilenameParameter($attachment->name);
            $body[] = '';
            $body[] = chunk_split(base64_encode($attachment->content));
        }

        $body[] = "--$mixedBoundary--";

        return implode("\r\n", $body);
    }

    /**
     * @param array<Attachment> $inlineAttachments
     */
    private function buildRelatedBody(
        ?string $text,
        ?string $html,
        array $inlineAttachments,
        string $relatedBoundary,
        ?string $alternativeBoundary,
    ): string {
        $body = [];
        $isAlternative = $text !== null
            && $html !== null;

        // Content part (HTML or alternative)
        $body[] = "--$relatedBoundary";

        if (
            $isAlternative
            && $alternativeBoundary !== null
        ) {
            $body[] = "Content-Type: multipart/alternative; boundary=\"$alternativeBoundary\"";
            $body[] = '';
            $body[] = $this->buildAlternativeBody($text, $html, $alternativeBoundary);
        } elseif ($html !== null) {
            $body[] = 'Content-Type: text/html; charset=UTF-8';
            $body[] = 'Content-Transfer-Encoding: quoted-printable';
            $body[] = '';
            $body[] = quoted_printable_encode($html);
        }

        // Inline attachments
        foreach ($inlineAttachments as $attachment) {
            $body[] = "--$relatedBoundary";
            $body[] = "Content-Type: $attachment->mimeType";
            $body[] = 'Content-Transfer-Encoding: base64';
            $body[] = "Content-ID: <$attachment->contentId>";
            $body[] = 'Content-Disposition: inline; ' . $this->formatFilenameParameter($attachment->name);
            $body[] = '';
            $body[] = chunk_split(base64_encode($attachment->content));
        }

        $body[] = "--$relatedBoundary--";

        return implode("\r\n", $body);
    }

    private function buildAlternativeBody(
        ?string $text,
        ?string $html,
        string $boundary,
    ): string {
        $body = [];

        // Text part
        if ($text !== null) {
            $body[] = "--$boundary";
            $body[] = 'Content-Type: text/plain; charset=UTF-8';
            $body[] = 'Content-Transfer-Encoding: quoted-printable';
            $body[] = '';
            $body[] = quoted_printable_encode($text);
        }

        // HTML part
        if ($html !== null) {
            $body[] = "--$boundary";
            $body[] = 'Content-Type: text/html; charset=UTF-8';
            $body[] = 'Content-Transfer-Encoding: quoted-printable';
            $body[] = '';
            $body[] = quoted_printable_encode($html);
        }

        // End boundary
        $body[] = "--$boundary--";

        return implode("\r\n", $body);
    }

    /**
     * Render the Content-Disposition filename parameter.
     *
     * A printable-ASCII name is sent as an RFC 2045 quoted-string with `"` and `\` escaped. Anything
     * else (non-ASCII or control characters) is percent-encoded per RFC 2231, so no raw byte from
     * the name can break out of the parameter or the header.
     */
    private function formatFilenameParameter(
        string $name,
    ): string {
        if (!preg_match('/[^\x20-\x7E]/', $name)) {
            return 'filename="' . addcslashes($name, '"\\') . '"';
        }

        return "filename*=UTF-8''" . rawurlencode($name);
    }

    /**
     * @throws RandomException
     */
    private function generateBoundary(): string
    {
        return '=_Part_' . bin2hex(random_bytes(16));
    }

    /**
     * @throws SmtpMessageException
     */
    private function assertNoCrlf(
        string $field,
        string $value,
    ): void {
        if (
            str_contains($value, "\r")
            || str_contains($value, "\n")
            || str_contains($value, "\x00")
        ) {
            throw SmtpMessageException::headerInjection($field, $value);
        }
    }

    /**
     * Format an address for a header.
     *
     * A non-ASCII display name is RFC 2047 encoded. An ASCII one is rendered by Address, which
     * wraps it in a quoted-string when it contains RFC 5322 specials. The injection check runs on
     * the raw value, since encoding would otherwise hide a CR or LF.
     *
     * @throws SmtpMessageException
     */
    private function formatAddress(
        string $field,
        Address $address,
    ): string {
        $this->assertNoCrlf($field, $address->toString());

        if ($address->name === null) {
            return $address->email;
        }

        if (preg_match('/[^\x20-\x7E]/', $address->name)) {
            return sprintf('%s <%s>', $this->encodeHeader($address->name), $address->email);
        }

        return $address->toString();
    }

    private function encodeHeader(
        string $value,
    ): string {
        // Check if the value contains non-ASCII characters
        if (!preg_match('/[^\x20-\x7E]/', $value)) {
            return $value;
        }

        // RFC 2047 Base64 encoding for non-ASCII headers
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }
}
