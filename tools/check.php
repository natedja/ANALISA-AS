<?php
// Cek persyaratan server:  php tools/check.php
$need = ['pdo_sqlite','curl','SimpleXML','mbstring','zip','json'];
echo "PHP " . PHP_VERSION . (version_compare(PHP_VERSION, '8.1', '>=') ? "  OK\n" : "  KURANG (butuh >= 8.1)\n");
foreach ($need as $e) echo str_pad($e, 12) . (extension_loaded($e) ? "OK\n" : "TIDAK ADA\n");
$d = __DIR__ . '/../data'; echo str_pad('data/', 12) . (is_writable($d) ? "bisa ditulis OK\n" : "TIDAK bisa ditulis (chmod/chown folder data)\n");
echo str_pad('.env', 12) . (is_file(__DIR__ . '/../.env') ? "ada OK\n" : "BELUM ADA (cp .env.example .env)\n");
