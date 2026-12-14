<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Http\Curl;

/**
 * Collects response header lines delivered by cURL's header callback.
 *
 * Interim (1xx) header blocks are discarded: the final non-1xx block wins,
 * mirroring how curl_getinfo(CURLINFO_RESPONSE_CODE) reports the final status.
 * Header names are normalized to lowercase and duplicate values are preserved
 * as a list. isComplete() flips to true once the final header block has been
 * terminated by its blank separator line.
 */
final class CurlHeaderCollector
{
    /**
     * @var array<string, list<string>>
     */
    private array $headers = [];

    private ?string $lastHeaderName = null;

    private ?int $blockStatus = null;

    private bool $complete = false;

    /**
     * Feeds one raw header line, including the blank separator line that ends
     * a header block. cURL delivers lines with their trailing CRLF.
     */
    public function feed(string $line): void
    {
        $line = rtrim($line, "\r\n");

        if ($line === '') {
            $this->complete = $this->blockStatus === null || $this->blockStatus >= 200;

            return;
        }

        if ($line[0] === ' ' || $line[0] === "\t") {
            $this->fold($line);

            return;
        }

        // A status line is recognized before the colon of an ordinary header
        // is looked for: its reason phrase may itself carry a colon. Read as
        // a header, it would never open a new block, so the interim status
        // and the interim headers would persist into the final response and
        // a final rejected answer would never be recognized as rejected.
        if (self::parseStatus($line) !== null) {
            $this->beginBlock($line);

            return;
        }

        $colon = strpos($line, ':');

        if ($colon === false) {
            $this->beginBlock($line);

            return;
        }

        $name = strtolower(rtrim(substr($line, 0, $colon)));
        $value = ltrim(substr($line, $colon + 1));

        if ($name === '') {
            return;
        }

        $this->headers[$name][] = $value;
        $this->lastHeaderName = $name;
        $this->complete = false;
    }

    /**
     * Returns the collected headers of the final response block.
     *
     * @return array<string, list<string>>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function isComplete(): bool
    {
        return $this->complete;
    }

    /**
     * Returns the status code of the current header block, when known.
     */
    public function status(): ?int
    {
        return $this->blockStatus;
    }

    private function beginBlock(string $statusLine): void
    {
        $this->headers = [];
        $this->lastHeaderName = null;
        $this->blockStatus = self::parseStatus($statusLine);
        $this->complete = false;
    }

    private function fold(string $line): void
    {
        if ($this->lastHeaderName === null) {
            return;
        }

        $values = $this->headers[$this->lastHeaderName];

        if ($values === []) {
            return;
        }

        $values[count($values) - 1] .= ' '.trim($line);
        $this->headers[$this->lastHeaderName] = $values;
    }

    private static function parseStatus(string $line): ?int
    {
        // The tokens of a status line are separated by whitespace runs: a
        // tab or a run of spaces between the version and the status code is
        // still a status line, exactly as the transfer itself reads it. A
        // line read as an ordinary header would never open a new block.
        $parts = preg_split('/[ \t]+/', $line, 3);

        if ($parts === false || count($parts) < 2 || preg_match('/^HTTP\/\d(?:\.\d)?$/i', $parts[0]) !== 1) {
            return null;
        }

        $status = (int) $parts[1];

        return $status > 0 ? $status : null;
    }
}
