<?php

// /order shim — same pattern as /onlineorder: when Apache's
// DirectoryIndex resolves /order/ to this file directly, boot the Slim
// front controller; when Slim is already running, do nothing (the route
// in src/Bootstrap/routes.php owns the request).
if (empty($GLOBALS['_VERANDA_SLIM_RUNNING'])) {
    require __DIR__ . '/../public/index.php';
    return;
}
