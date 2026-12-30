<?php
// Temporary diagnostic: answers without touching the database.
// If this responds while the pages hang, the problem is MySQL, not PHP.
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
echo "ok " . date('c') . "\n";
