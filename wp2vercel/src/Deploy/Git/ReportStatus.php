<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

final class ReportStatus
{
    private const DATA_BAND = 1;
    private const PROGRESS_BAND = 2;
    private const ERROR_BAND = 3;
    private const MESSAGE_LINES = 8;

    private function __construct(
        public readonly string $unpack,
        public readonly array $refs,
        public readonly array $messages,
    ) {
    }

    public static function parse(string $body, bool $sideBand): self
    {
        $report = $body;
        $remote = '';
        if ($sideBand) {
            $report = '';
            foreach (PktLine::decode($body) as $packet) {
                if ($packet === null || $packet === '') {
                    continue;
                }
                $band = ord($packet[0]);
                $payload = substr($packet, 1);
                if ($band === self::DATA_BAND) {
                    $report .= $payload;
                } elseif ($band === self::PROGRESS_BAND || $band === self::ERROR_BAND) {
                    $remote .= $payload . ($band === self::ERROR_BAND ? "\n" : '');
                }
            }
        }
        $messages = self::messages($remote);

        $unpack = null;
        $refs = [];
        foreach ($report === '' ? [] : PktLine::decode($report) as $packet) {
            if ($packet === null) {
                break;
            }
            $line = rtrim($packet, "\n");
            if (str_starts_with($line, 'unpack ')) {
                $unpack = substr($line, strlen('unpack '));
            } elseif (str_starts_with($line, 'ok ')) {
                $refs[substr($line, strlen('ok '))] = '';
            } elseif (str_starts_with($line, 'ng ')) {
                [$ref, $reason] = array_pad(explode(' ', substr($line, strlen('ng ')), 2), 2, '');
                $refs[$ref] = $reason === '' ? 'rejected' : $reason;
            }
        }
        if ($unpack === null) {
            throw new GitProtocolError('no push report' . ($messages === [] ? '' : ': ' . implode(' ', $messages)));
        }
        return new self($unpack, $refs, $messages);
    }

    public function unpacked(): bool
    {
        return $this->unpack === 'ok';
    }

    public function accepted(): bool
    {
        return $this->unpacked() && $this->refs !== [] && array_filter($this->refs) === [];
    }

    public function rejections(): array
    {
        return array_filter($this->refs);
    }

    public function summary(): string
    {
        $parts = [];
        if (!$this->unpacked()) {
            $parts[] = 'unpack ' . $this->unpack;
        }
        foreach ($this->rejections() as $ref => $reason) {
            $parts[] = $ref . ': ' . $reason;
        }
        if ($this->messages !== []) {
            $parts[] = 'GitHub said: ' . implode(' ', $this->messages);
        }
        return implode('; ', $parts);
    }

    private static function messages(string $remote): array
    {
        $lines = preg_split('~[\r\n]+~', $remote, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lines = array_values(array_filter(array_map('trim', $lines), static fn(string $line): bool => $line !== ''));
        return array_slice($lines, 0, self::MESSAGE_LINES);
    }
}
