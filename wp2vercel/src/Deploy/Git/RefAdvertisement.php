<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

final class RefAdvertisement
{
    private const SERVICE_LINE = '# service=';
    private const NO_REFS = 'capabilities^{}';

    private function __construct(private readonly array $refs, private readonly array $capabilities)
    {
    }

    public static function parse(string $body): self
    {
        $packets = PktLine::decode($body);
        $index = 0;
        if (isset($packets[0]) && str_starts_with($packets[0], self::SERVICE_LINE)) {
            $index = array_key_exists(1, $packets) && $packets[1] === null ? 2 : 1;
        }
        if (!array_key_exists($index, $packets)) {
            throw new GitProtocolError('the answer lists no branches and no capabilities');
        }

        $refs = [];
        $capabilities = null;
        for (; $index < count($packets) && $packets[$index] !== null; $index++) {
            $line = rtrim($packets[$index], "\n");
            $separator = strpos($line, "\0");
            if ($separator !== false) {
                $capabilities ??= self::capabilities(substr($line, $separator + 1));
                $line = substr($line, 0, $separator);
            }
            if (preg_match('~^([0-9a-f]{40}) (\S+)$~', $line, $match) !== 1) {
                throw new GitProtocolError('a branch is listed in an unexpected format');
            }
            if ($match[2] !== self::NO_REFS && !str_ends_with($match[2], '^{}')) {
                $refs[$match[2]] = $match[1];
            }
        }
        if ($capabilities === null) {
            throw new GitProtocolError('the answer lists no capabilities');
        }
        return new self($refs, $capabilities);
    }

    public function id(string $ref): string
    {
        return $this->refs[$ref] ?? '';
    }

    public function under(string $prefix): array
    {
        return array_filter($this->refs, static fn(string $ref): bool => str_starts_with($ref, $prefix), ARRAY_FILTER_USE_KEY);
    }

    public function hasBranches(): bool
    {
        foreach (array_keys($this->refs) as $ref) {
            if (str_starts_with((string) $ref, 'refs/heads/')) {
                return true;
            }
        }
        return false;
    }

    public function supports(string $capability): bool
    {
        return array_key_exists($capability, $this->capabilities);
    }

    public function capability(string $capability): string
    {
        return $this->capabilities[$capability] ?? '';
    }

    private static function capabilities(string $text): array
    {
        $capabilities = [];
        foreach (preg_split('~\s+~', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            [$name, $value] = array_pad(explode('=', $word, 2), 2, '');
            $capabilities[$name] = $value;
        }
        return $capabilities;
    }
}
