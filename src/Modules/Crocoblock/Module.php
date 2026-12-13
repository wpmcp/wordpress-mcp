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
 * contributed to the theme pair (Ops\JetEngine_Ops, Ops\JetEngine_Values_Ops,
 * Ops\JetSmartFilters_Ops), the CMB2 and ACF
 * Extended precedent, so no top-level tool is added for any Jet plugin.
 *
 * No Requires: Plugin_Refusal already names JetEngine (the plugin-data
 * JetEngine ops use it), and the ops answer jetengine_inactive themselves.
 * No Owns_Data: the JetEngine definitions it writes belong to the site.
 *
 * Left out of the wporg flavor for now: its writes are pro ops in the same
 * contributor as the free reads, and the wporg build ships no paid
 * predicate (the build's stage_registry drops this folder, and
 * WporgStripTest stages the same way). Splitting the reads into their own
 * contributor would let them ship there too.
 */
#[Module_Declaration(
    id: 'crocoblock',
    group: 'crocoblock',
    order: 9000,
    tier: Tier::Free,
    exclude_flavors: ['wporg'],
)]
final class Module
{
}
