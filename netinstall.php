<?php

// Kept so that the page's address for net install still works. The work is
// done in index.php, behind the same access check as everything else.
$_GET['netinstall'] = '1';
require __DIR__ . '/index.php';
