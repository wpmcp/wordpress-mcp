<?php

declare(strict_types=1);

namespace WPMCP\Admin\History;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * One recorded change on the Agent History screen: the operation, the item
 * before and after it (snapshots, see Change_Summary), the lines naming what
 * changed and the AI app behind it.
 */
final class Step
{
    /**
     * @param array<mixed>|null $before  The operation's own snapshot, or null when it has none.
     * @param array<mixed>|null $after   The item just after the change, or null when unknown.
     * @param list<string>      $details What changed, from Change_Summary::details().
     * @param string            $client  The AI app's name, or "" when the request log names none.
     */
    public function __construct(
        public readonly Operation $op,
        public readonly ?array $before,
        public readonly ?array $after,
        public readonly array $details,
        public readonly string $client,
    ) {
    }

    public function state(): State
    {
        return $this->op->state();
    }
}
