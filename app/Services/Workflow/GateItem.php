<?php

namespace App\Services\Workflow;

use App\Support\Text;

/**
 * One thing a gate found missing before a record may move on (spec §5.10, S7): what is
 * missing, in words the reader understands, where it is put right, and whether it stops the
 * step (a block) or only asks the person to look (a warning).
 */
final class GateItem
{
    public function __construct(
        public readonly Text $message,
        public readonly ?string $url = null,
        public readonly bool $blocks = true,
        public readonly ?string $action = null,
    ) {}

    public static function block(Text $message, ?string $url = null): self
    {
        return new self($message, $url, true);
    }

    public static function warn(Text $message, ?string $url = null): self
    {
        return new self($message, $url, false);
    }
}
