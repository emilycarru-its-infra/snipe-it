<?php

namespace App\Mail;

use DateTimeInterface;
use Stringable;

/**
 * Makes values from records safe to put in a Markdown email.
 *
 * Escaping HTML is not enough: the result is then read as Markdown, where a
 * line break, pipe or bracket in a vendor's text could add a row, link or
 * heading of its own. This cleans the values, never the template around them.
 *
 * A custom template can read any property of a record it is given, and of
 * the records that one leads to. Wrapping a record cleans each as it is read.
 */
final class CleanEmailValue implements Stringable
{
    private function __construct(private readonly object $record) {}

    /** One line with no control or invisible characters, for plain text. */
    public static function line(mixed $value): string
    {
        $value = mb_scrub((string) $value, 'UTF-8');
        // Invisible formatting, such as text that reverses what follows it.
        $value = (string) preg_replace('/\p{Cf}+/u', '', $value);

        return trim((string) preg_replace('/[\p{Cc}\p{Z}]+/u', ' ', $value));
    }

    /** One line that Markdown shows as written, whether or not HTML is escaped. */
    public static function markdown(mixed $value): string
    {
        $value = self::line($value);

        // Left alone so views can still compare them. Too plain to be Markdown.
        if (preg_match('/^-?\d+(\.\d+)?\z/', $value)) {
            return $value;
        }

        // Not a backslash for these: once "<" is escaped as "&lt;", Markdown
        // would take a backslash as belonging to the "&". A lookalike is safe
        // even where a template prints the value without escaping it.
        $value = strtr($value, ['<' => '‹', '>' => '›']);
        $value = (string) preg_replace('/[\\\\`*_\[\]|~]/', '\\\\$0', $value);

        // These only mean something at the start of a line: a heading, list,
        // rule or table divider, and a numbered list.
        $value = (string) preg_replace('/^[#+\-=:]/', '\\\\$0', $value);

        return (string) preg_replace('/^(\d+)([.)])/', '$1\\\\$2', $value);
    }

    /** Clean text, everything in a list, or each property read from a record. */
    public static function wrap(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)
            || $value instanceof DateTimeInterface || $value instanceof self) {
            return $value;
        }

        if (is_iterable($value)) {
            $clean = [];
            foreach ($value as $key => $item) {
                $clean[is_string($key) ? self::markdown($key) : $key] = self::wrap($item);
            }

            return $clean;
        }

        return is_object($value) ? new self($value) : self::markdown($value);
    }

    /**
     * Clean an email's data. The names are the template's own, so they stay.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function data(array $data): array
    {
        return array_map(self::wrap(...), $data);
    }

    public function __isset(string $name): bool
    {
        return isset($this->record->{$name});
    }

    public function __get(string $name): mixed
    {
        return self::wrap($this->record->{$name});
    }

    public function __toString(): string
    {
        return $this->record instanceof Stringable ? self::markdown((string) $this->record) : '';
    }
}
