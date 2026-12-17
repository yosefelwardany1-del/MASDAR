<?php

namespace App\Services\Workflow;

use App\Support\Text;
use Illuminate\Validation\ValidationException;

/**
 * What a gate found before a record moves to its next stage (spec §5.10, S7 "gates before each
 * transition"): the list of what is missing, each item blocking or a warning. The screen shows
 * it before the button (`<x-gate>`); the writer calls assert(), which refuses with the same list
 * under the `gate` key, so the person reads what to do rather than a general error.
 */
final class GateResult
{
    /** @param list<GateItem> $items */
    public function __construct(public readonly Text $title, private array $items = []) {}

    public static function for(Text $title): self
    {
        return new self($title);
    }

    public function add(GateItem $item): self
    {
        $this->items[] = $item;

        return $this;
    }

    public function blockIf(bool $missing, Text $message, ?string $url = null): self
    {
        return $missing ? $this->add(GateItem::block($message, $url)) : $this;
    }

    public function warnIf(bool $missing, Text $message, ?string $url = null): self
    {
        return $missing ? $this->add(GateItem::warn($message, $url)) : $this;
    }

    /** A check S7 allows to be a block or a warning: a switch on Lists & options decides. */
    public function checkIf(bool $missing, bool $blocks, Text $message, ?string $url = null): self
    {
        return $missing ? $this->add(new GateItem($message, $url, $blocks)) : $this;
    }

    public function merge(self $other): self
    {
        foreach ($other->items() as $item) {
            $this->items[] = $item;
        }

        return $this;
    }

    /** @return list<GateItem> */
    public function items(): array
    {
        return $this->items;
    }

    /** @return list<GateItem> */
    public function blocking(): array
    {
        return array_values(array_filter($this->items, fn (GateItem $i) => $i->blocks));
    }

    /** @return list<GateItem> */
    public function warnings(): array
    {
        return array_values(array_filter($this->items, fn (GateItem $i) => ! $i->blocks));
    }

    public function passes(): bool
    {
        return $this->blocking() === [];
    }

    public function isClear(): bool
    {
        return $this->items === [];
    }

    /**
     * Refuse when anything blocks. Warnings stop the step too unless the person has seen them
     * and goes on anyway ($warningsSeen, the form's "go on anyway" box).
     *
     * @throws ValidationException
     */
    public function assert(bool $warningsSeen = true, string $key = 'gate'): void
    {
        $stopping = $warningsSeen ? $this->blocking() : $this->items;
        if ($stopping === []) {
            return;
        }

        throw ValidationException::withMessages([
            $key => array_map(fn (GateItem $i) => $i->message->render(), $stopping),
        ]);
    }
}
