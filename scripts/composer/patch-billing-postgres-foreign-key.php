<?php

declare(strict_types=1);

// Create the invoice primary key before its self-referencing foreign key.
$path = __DIR__.'/../../vendor/padosoft/laravel-billing/database/migrations/2026_11_24_000000_create_padosoft_billing_tables.php';
$source = is_file($path) ? file_get_contents($path) : false;
$inlineKey = <<<'PHP'
            $table->foreignUlid('original_id')->nullable()->constrained('pado_billing_invoices');
PHP;
$nextTable = <<<'PHP'
        Schema::create('pado_billing_sequences', function (Blueprint $table): void {
PHP;
$deferredKey = <<<'PHP'
        Schema::table('pado_billing_invoices', function (Blueprint $table): void {
            $table->foreign('original_id')->references('id')->on('pado_billing_invoices');
        });

PHP;

if ($source !== false && substr_count($source, $deferredKey) === 1 && ! str_contains($source, $inlineKey)) {
    exit(0);
}

if ($source === false || substr_count($source, $inlineKey) !== 1 || substr_count($source, $nextTable) !== 1) {
    fwrite(STDERR, "Cannot apply the PostgreSQL compatibility patch to the Laravel Billing invoice migration.\n");
    exit(1);
}

$source = str_replace($inlineKey, <<<'PHP'
            $table->foreignUlid('original_id')->nullable();
PHP, $source);
$source = str_replace($nextTable, $deferredKey."\n".$nextTable, $source);

if (file_put_contents($path, $source) === false) {
    fwrite(STDERR, "Cannot write the patched Laravel Billing invoice migration.\n");
    exit(1);
}
