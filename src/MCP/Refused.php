<?php

declare(strict_types=1);

namespace WPMCP\MCP;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * An expected refusal thrown from deep inside a tool, carrying the WP_Error
 * the caller gets: its own code, its data and, when it has one, the issue
 * #627 contract under 'unavailable' (issue #1269). The Registrar returns
 * the carried WP_Error instead of ability_callback_exception, so a client
 * can tell the refusal from a crashed callback without reading the message.
 *
 * A RuntimeException, so a direct caller that caught the plain exception
 * before behaves as it did.
 * @api pro
 */
final class Refused extends \RuntimeException
{
    private \WP_Error $error;

    /** @api pro */
    public function __construct(\WP_Error $error)
    {
        parent::__construct(esc_html($error->get_error_message()));
        $this->error = $error;
    }

    /** @api pro */
    public function error(): \WP_Error
    {
        return $this->error;
    }
}
