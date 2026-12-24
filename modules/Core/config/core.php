<?php

declare(strict_types=1);

return [
    /*
    | Base domain for tenant platform subdomains: {slug}.{platform_domain}
    */
    'platform_domain' => env('CORE_PLATFORM_DOMAIN', 'rightally.app'),

    // DM1: added to a brokerage's name for its back-office address ("-office": acme-office.rightally.app), so its public
    // website can have acme.rightally.app on the same domain (SITES_PLATFORM_DOMAIN set to the same domain). Empty keeps
    // the back office at acme.rightally.app.
    'office_suffix' => (string) env('CORE_OFFICE_SUFFIX', ''),

    /*
    | Host serving the RightAlly HQ console (resolves to the HQ tenant).
    */
    'hq_host' => env('CORE_HQ_HOST', 'app.rightally.io'),

    // Dec 2026: alerts on phones and computers (php artisan push:keys writes these into .env).
    'webpush' => ['public' => env('WEBPUSH_PUBLIC_KEY', ''), 'private' => env('WEBPUSH_PRIVATE_KEY', ''), 'subject' => env('WEBPUSH_SUBJECT', 'mailto:support@rightally.io')],

    // EM5: who signs the welcome a new brokerage receives (thank-you page and first email).
    'welcome_signer' => ['name' => env('CORE_WELCOME_SIGNER_NAME', 'Sunil'), 'title' => env('CORE_WELCOME_SIGNER_TITLE', 'CEO, RightAlly')],

    // UI2: while testing before launch, two-step sign-in can be paused until a date (at most 30 days ahead). Everyone
    // still sees the reminder, launch:check reports it, and it switches itself back on at the date. Leave empty.
    'two_factor_paused_until' => env('SECURITY_TWO_FACTOR_PAUSED_UNTIL'),

    // SEC1 (24 Dec 2026): at go-live (rightally.io), owners, HQ staff and anyone with money access must use a second
    // step (passkey or authenticator app), with GRACE_DAYS to set it up. Off while testing (owner's decision of 16 Dec:
    // optional for everyone during the test period). launch:check reports it until it is on.
    'require_two_factor_for_admins' => (bool) env('SECURITY_REQUIRE_2FA_FOR_ADMINS', false),

    // SEC1: addresses that are never blocked automatically (comma-separated IPs or ranges, e.g. the team's office).
    'shield_allow' => env('SECURITY_ALLOW_IPS', ''),

    // SEC1: owners, HQ staff and money access are signed out after this many minutes without using RightAlly
    // ("Remember me" included). Agents keep the normal session.
    'admin_idle_minutes' => (int) env('SECURITY_ADMIN_IDLE_MINUTES', 60),

    // OB1 (specs/core/20): Watchtower. The running release and commit (set at build time), and who gets problem
    // emails until HQ names people in HQ › Watchtower (comma-separated).
    'release' => env('APP_RELEASE', 'dev'),
    'commit' => env('APP_COMMIT'),
    'watchtower' => [
        'emails' => env('WATCHTOWER_EMAILS', ''),
        'timing_sample' => (float) env('WATCHTOWER_TIMING_SAMPLE', 0.02),
        // Dec 2026 (owner's request): serious problems become GitHub issues, which a daily task fixes. Off until a token
        // that can only write issues on this one repository is set (Watchtower\GitHubIssues).
        'github' => ['token' => env('WATCHTOWER_GITHUB_TOKEN', ''), 'repo' => env('WATCHTOWER_GITHUB_REPO', 'srinivas182/ally-mcsright')],
    ],

    /*
    | Hosts that run without a tenant (local development and the starter-kit
    | routes until Identity moves them onto tenant domains in Sprints 3-4).
    */
    'central_hosts' => array_filter(array_map('trim', explode(',', (string) env('CORE_CENTRAL_HOSTS', 'localhost,127.0.0.1')))),

    /*
    | Logical database connections. Null means "use the default connection".
    | Production sets these to the control-plane and cell connections.
    */
    // Sprint 63: load balancers to trust for the visitor's address and https (comma-separated, or "*"); empty means
    // the private network ranges (Http\Middleware\TrustLoadBalancer).
    'trusted_proxies' => env('TRUSTED_PROXIES', ''),

    // SX2: the content security policy (Security\ContentSecurityPolicy). "report" sends it report-only, so browsers
    // report what it would block (HQ → Controls) and nothing breaks; "enforce" blocks; "off" sends none. Switch to
    // "enforce" once two weeks of reports show only expected items (docs/specs/core/12).
    'csp' => env('CSP_MODE', 'report'),

    // MK2: "Try it now" from RightAlly's website (a demo brokerage with made-up clients). Off until HQ turns it on.
    'demo' => (bool) env('DEMO_ENABLED', false),

    'connections' => [
        'control' => env('CORE_CONTROL_CONNECTION'),
        'cell' => env('CORE_CELL_CONNECTION'),
        'audit' => env('CORE_AUDIT_CONNECTION'),
        'audit_maintenance' => env('CORE_AUDIT_MAINTENANCE_CONNECTION'),
        'listings' => env('CORE_LISTINGS_CONNECTION'),
    ],

    /*
    | SEC1: virus scanning of every upload. "off" locally and in tests; "clamav" in production with the clamav compose
    | profile (or a clamd on CORE_VIRUS_SCAN_HOST/PORT, or a unix socket). When the scanner can't be reached: "block"
    | (default) refuses the upload, "allow" lets it through and logs it.
    */
    'virus_scan' => [
        'driver' => env('CORE_VIRUS_SCAN', 'off'),
        'host' => env('CORE_VIRUS_SCAN_HOST', 'clamav'),
        'port' => (int) env('CORE_VIRUS_SCAN_PORT', 3310),
        'socket' => env('CORE_VIRUS_SCAN_SOCKET', ''),
        'timeout' => (float) env('CORE_VIRUS_SCAN_TIMEOUT', 30),
        'when_unavailable' => env('CORE_VIRUS_SCAN_UNAVAILABLE', 'block'),
    ],

    /*
    | Breached-password check (Have I Been Pwned, k-anonymity) on every new password.
    */
    'breached_password_check' => (bool) env('CORE_BREACHED_PASSWORD_CHECK', true),

    /*
    | Component workbench at /dev/design: always on locally; set CORE_DESIGN_GALLERY=true to
    | enable it in a staging environment for design review. Never enable in production.
    */
    'design_gallery' => (bool) env('CORE_DESIGN_GALLERY', false),

    'domain_cache_ttl' => (int) env('CORE_DOMAIN_CACHE_TTL', 300),

    'slug' => [
        'min' => 3,
        'max' => 40,
        // DP1: workspaces RightAlly runs itself (the design demo website): never suspended, closed or deleted.
        'protected' => ['demo'],
        'reserved' => [
            'www', 'app', 'api', 'admin', 'hq', 'mail', 'support', 'help', 'status', 'docs',
            'blog', 'cdn', 'static', 'assets', 'auth', 'login', 'billing', 'rightally', 'mcp', 'sites',
        ],
    ],

    // Central host for Google/Microsoft sign-in redirects (one registered address for every brokerage).
    'sso_host' => env('CORE_SSO_HOST', 'auth.rightally.app'),

    // One AI assistant (MCP) address for every brokerage (specs/connect/03, M2b): people pick their brokerage by email.
    'mcp_host' => env('CORE_MCP_HOST', 'mcp.rightally.app'),
];
