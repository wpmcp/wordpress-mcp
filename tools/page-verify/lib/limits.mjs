// Bounds shared by every command. Inputs past a bound are refused, outputs
// past a bound are cut, so one odd page or file cannot grow a result.

export const TOOL_NAME = 'wpmcp-page-verify';
export const TOOL_VERSION = '0.1.0';

export const SCHEMA_BROWSER = 'wpmcp.browser-check/1';
export const SCHEMA_RUN = 'wpmcp.verify-run/1';
export const SCHEMA_REPORT = 'wpmcp.verify-report/1';
export const SCHEMA_MANIFEST = 'wpmcp.verify-manifest/1';

export const MAX_JSON_BYTES = 2 * 1024 * 1024;
export const MAX_URL_LENGTH = 2048;
export const MAX_RECIPE_IDS = 300;
export const MAX_VIEWPORTS = 6;
export const MIN_VIEWPORT_WIDTH = 240;
export const MAX_VIEWPORT_WIDTH = 3840;
export const MIN_VIEWPORT_HEIGHT = 320;
export const MAX_VIEWPORT_HEIGHT = 2400;
export const DEFAULT_VIEWPORT_HEIGHT = 800;
export const DEFAULT_VIEWPORTS = [360, 768, 1440];

export const MAX_TARGETS = 20;
export const MAX_LABEL = 80;
export const MAX_TARGET_TEXT = 200;
export const MAX_EXTRA_ORIGINS = 5;

export const MAX_PAGES = 10;
export const MAX_CHECKS = 10;
export const MAX_CHECK_VALUE = 500;
export const MAX_DENIED_SAMPLE = 10;
export const MAX_FINDINGS = 60;
// Screenshots: one image at most 8 MiB; one page (one browser check, all
// widths and targets) at most 40 MiB; one site run at most 160 MiB; the
// images one report copies at most 64 MiB. An image past a bound is not
// written, and the result says why.
export const MAX_SCREENSHOT_BYTES = 8 * 1024 * 1024;
export const MAX_SHOT_BYTES_PER_PAGE = 40 * 1024 * 1024;
export const MAX_SHOT_BYTES_PER_RUN = 160 * 1024 * 1024;
export const MAX_REPORT_SHOT_BYTES = 64 * 1024 * 1024;
export const MAX_SCREENSHOT_PAIRS = 24;
// A target image covers the target's box plus this margin, cut to the viewport.
export const TARGET_SHOT_MARGIN = 48;

export const TIMEOUTS = {
	navigation: { default: 15000, min: 500, max: 60000 },
	settle: { default: 3000, min: 0, max: 15000 },
	target: { default: 5000, min: 500, max: 15000 },
	page: { default: 60000, min: 2000, max: 180000 },
};

export const CHECK_TYPES = ['h1_equals', 'title_equals', 'text_absent', 'text_contains', 'link_equals'];

// Exit statuses of every command.
export const EXIT = { pass: 0, fail: 1, inconclusive: 2, usage: 3, setup: 4 };

export const LIMITS_NOTE =
	'The obstruction check tests one point, the center of the target after scrolling it into view, at one moment after the page settled. ' +
	'It does not prove that a visitor can click the target or that the page is accessible.';
