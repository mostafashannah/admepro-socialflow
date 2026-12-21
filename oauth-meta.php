<?php
// OAuth discovery documents. ?type=resource → protected resource metadata (RFC 9728), otherwise → authorization server metadata (RFC 8414).
require_once __DIR__ . '/oauth-lib.php';
oa_cors();
oa_json(($_GET['type'] ?? '') === 'resource' ? oa_resource_meta() : oa_as_meta());
