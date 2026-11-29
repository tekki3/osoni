<!doctype html>
<html lang="en-US">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $name }} API reference</title>
    <link rel="stylesheet" href="/assets/css/api-docs.css">
    <script src="/assets/js/api-docs.js" defer></script>
</head>
<body>
    <header class="docs-header">
        <a href="/" class="docs-brand">{{ $name }}</a>
        <nav aria-label="API documentation">
            <a href="#api-reference">API reference</a>
            <a href="/api/openapi.json" download="openapi.json">Download OpenAPI</a>
        </nav>
    </header>
    <main>
        <div class="docs-intro">
            <h1>API reference</h1>
            <p>Explore endpoints and send requests to this server. Protected endpoints require a verified user's bearer token issued with <code>php osoni api:token</code>.</p>
            <p>Use <strong>Authorize</strong> to enter the token. It stays in this tab's memory only; never use a real production token on a shared device.</p>
        </div>
        <noscript><p class="docs-intro">Enable JavaScript for interactive documentation, or download the OpenAPI definition above.</p></noscript>
        <div class="docs-explorer" id="api-reference">
            <section class="authorization" aria-labelledby="authorization-heading">
                <div>
                    <h2 id="authorization-heading">Authorization</h2>
                    <p>Enter a bearer token for protected operations. Public operations do not use it.</p>
                </div>
                <form id="authorization-form">
                    <label for="bearer-token">Bearer token</label>
                    <div class="authorization-controls">
                        <input id="bearer-token" type="password" autocomplete="off" spellcheck="false">
                        <button type="submit">Authorize</button>
                        <button type="button" class="button-secondary" id="clear-token">Clear</button>
                    </div>
                    <p id="authorization-status" role="status">Not authorized</p>
                </form>
            </section>
            <div class="reference-heading">
                <div><h2>Operations</h2><p>Choose an endpoint to inspect its contract and send a request.</p></div>
                <label for="operation-filter">Filter operations
                    <input id="operation-filter" type="search" placeholder="Method, path, or summary">
                </label>
            </div>
            <div id="docs-error" class="notice" role="alert" hidden>Documentation could not load. Reload this page or download the OpenAPI definition above.</div>
            <p id="docs-loading" role="status">Loading operations…</p>
            <div id="operations"></div>
            <p id="no-operations" hidden>No operations match your filter.</p>
        </div>
    </main>
</body>
</html>
