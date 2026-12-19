# WordPress AI prompt: edit a campaign page, then verify what visitors get

Use this when a live page changes offer and you want proof that the new headline is there, the old offer is gone, the browser tab no longer shows it and the button points to the right place. Works in Claude, Claude Code, ChatGPT or Cursor connected to WPMCP. The check is part of the free plugin, and so is editing block editor pages. Editing Elementor content through WPMCP needs Pro; on the free plugin, make that change in Elementor yourself and ask for step 3 only. Try it on a staging page first.

```text
You are editing one published page on my WordPress site through the WPMCP server. Use one session_id for every write in this task and tell me what it is.

Page: <URL or post ID>
Change: <for example: replace the Summer sale with the Winter sale, and point the Buy now button to /checkout/>

1. Read the page with get-page-snapshot, and find the old text with search-content so you know every place it is used. Then tell me the checks you will run afterwards: the exact H1, the old text that must be gone, the button text with its link, and the full browser tab title the page should have (read the current one from the page's <title>; it usually ends with the site name). Wait for me to agree to the checks and the change.
2. Make only the agreed change, with the usual editing tools. If the page is a draft, do not publish it; tell me instead.
3. Verify with one get-rendered-html call: post_id, checks_only: true, and the agreed checks (h1_equals, text_absent, link_equals, title_equals).
4. Report each check as pass, fail or inconclusive, with its reason. Do not call an inconclusive check a pass. text_absent covers the page body only and title_equals the browser tab title, so also read the meta description (with get-seo-meta when an SEO plugin is active) and tell me if the old text is still there.
5. If a check fails or is inconclusive, stop and tell me what it could mean: a cached copy, a second H1 from the theme, the old page title in a menu, a tab title set in an SEO plugin rather than taken from the page title, the same button text used twice, a redirect. Do not edit again, clear a cache, publish or undo unless I ask.
6. Give me the page URL, the operation_id and how to undo: rollback-operation with that id, or the Restore button on WPMCP > History in wp-admin.
```

What to expect: the check reads the page once, as a logged-out visitor, and returns a short list of results instead of the page. It reads HTML, so it cannot tell you how the page looks or whether the checkout works. Open the page in a browser for that. The reasons are explained in [Page checks](../docs/reference/tools.md#page-checks).
