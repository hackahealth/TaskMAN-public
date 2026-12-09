<?php
// Fallback when the host ignores .htaccess: never list this folder, send visitors to the app.
header('Location: public/');
exit;
