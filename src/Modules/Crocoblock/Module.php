<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock;

use WPMCP\Api\V1\Attribute\Module as Module_Declaration;
use WPMCP\Api\V1\Value\Tier;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Crocoblock (wpmcp-pro#329): module declaration only. Its ops are
 * contributed to the theme pair (Ops\JetEngine_Ops), the CMB2 and ACF
 * Extended precedent, so no top-level tool is added for any Jet plugin.
 *
 * No Requires: Plugin_Refusal already names JetEngine (the plugin-data
 * JetEngine ops use it), and the ops answer jetengine_inactive themselves.
 * No Owns_Data: the JetEngine definitions it writes belong to the site.
 */
#[Module_Declaration(
    id: 'crocoblock',
    group: 'crocoblock',
    order: 9000,
    tier: Tier::Free,
)]
final class Module
{
}
