<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

final class PktLine
{
    public const FLUSH = '0000';
    public const MAX_PAYLOAD_BYTES = 65516;

    private const LENGTH_DIGITS = 4;

    public static function encode(string $payload): string
    {
        $length = strlen($payload);
        if ($length === 0 || $length > self::MAX_PAYLOAD_BYTES) {
            throw new GitProtocolError(sprintf('A pkt-line holds 1 to %d bytes, not %d.', self::MAX_PAYLOAD_BYTES, $length));
        }
        return sprintf('%04x', $length + self::LENGTH_DIGITS) . $payload;
    }

    public static function decode(string $stream): array
    {
        $packets = [];
        $offset = 0;
        $end = strlen($stream);
        while ($offset < $end) {
            $prefix = substr($stream, $offset, self::LENGTH_DIGITS);
            if (strlen($prefix) !== self::LENGTH_DIGITS || !ctype_xdigit($prefix)) {
                throw new GitProtocolError(sprintf('malformed pkt-line at byte %d', $offset));
            }
            $length = (int) hexdec($prefix);
            if ($length < self::LENGTH_DIGITS) {
                $packets[] = null;
                $offset += self::LENGTH_DIGITS;
                continue;
            }
            if ($offset + $length > $end) {
                throw new GitProtocolError('the answer ends inside a pkt-line');
            }
            $packets[] = substr($stream, $offset + self::LENGTH_DIGITS, $length - self::LENGTH_DIGITS);
            $offset += $length;
        }
        return $packets;
    }
}
