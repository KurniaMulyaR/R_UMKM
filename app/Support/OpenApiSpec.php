<?php

namespace App\Support;

class OpenApiSpec
{
    /**
     * Dokumen OpenAPI 3.0 untuk REST API v1, disusun dari definisi endpoint di bawah.
     *
     * @return array<string, mixed>
     */
    public static function build(string $baseUrl): array
    {
        $page = [
            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1]],
            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]],
        ];
        $search = [['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string']]];
        $ok = fn (string $description) => ['200' => ['description' => $description], '401' => ['description' => 'Token tidak valid'], '429' => ['description' => 'Melebihi batas permintaan']];
        $secured = [['bearerAuth' => []]];

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'R Kasir REST API', 'version' => '1.0.0', 'description' => 'Autentikasi memakai header Authorization: Bearer <token>. Setiap token terikat ke satu toko, satu outlet, dan satu pengguna. Penjualan lewat API memakai shift kas terbuka milik pengguna token.'],
            'servers' => [['url' => $baseUrl]],
            'components' => ['securitySchemes' => ['bearerAuth' => ['type' => 'http', 'scheme' => 'bearer']]],
            'paths' => [
                '/products' => ['get' => ['summary' => 'Daftar produk beserta harga eceran', 'security' => $secured, 'parameters' => array_merge($page, $search), 'responses' => $ok('Daftar produk')]],
                '/stock' => ['get' => ['summary' => 'Stok per varian di outlet token', 'security' => $secured, 'parameters' => array_merge($page, [['name' => 'variant_id', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'uuid']]]), 'responses' => $ok('Stok')]],
                '/customers' => [
                    'get' => ['summary' => 'Daftar pelanggan', 'security' => $secured, 'parameters' => array_merge($page, $search), 'responses' => $ok('Daftar pelanggan')],
                    'post' => ['summary' => 'Tambah pelanggan (butuh akses tulis)', 'security' => $secured, 'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string'], 'phone' => ['type' => 'string'], 'email' => ['type' => 'string'], 'address' => ['type' => 'string']]]]]], 'responses' => ['201' => ['description' => 'Pelanggan dibuat'], '403' => ['description' => 'Token hanya baca']]],
                ],
                '/sales' => [
                    'get' => ['summary' => 'Daftar penjualan', 'security' => $secured, 'parameters' => array_merge($page, [['name' => 'from', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date']], ['name' => 'to', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date']], ['name' => 'customer_id', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'uuid']]]), 'responses' => $ok('Daftar penjualan')],
                    'post' => ['summary' => 'Buat penjualan (butuh akses tulis dan header Idempotency-Key)', 'security' => $secured, 'parameters' => [['name' => 'Idempotency-Key', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string', 'maxLength' => 120]]],
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => ['items', 'payments'], 'properties' => [
                            'customer_id' => ['type' => 'string', 'format' => 'uuid'], 'notes' => ['type' => 'string'], 'cash_received' => ['type' => 'number'],
                            'items' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['variant_id', 'quantity'], 'properties' => ['variant_id' => ['type' => 'string', 'format' => 'uuid'], 'quantity' => ['type' => 'number'], 'unit_id' => ['type' => 'string', 'format' => 'uuid']]]],
                            'payments' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['method', 'amount'], 'properties' => ['method' => ['type' => 'string', 'enum' => ['cash', 'bank_transfer', 'qris_external', 'credit']], 'amount' => ['type' => 'number']]]],
                        ]]]]],
                        'responses' => ['201' => ['description' => 'Penjualan dibuat'], '200' => ['description' => 'Permintaan ulang dengan kunci yang sama; penjualan pertama dikembalikan'], '403' => ['description' => 'Token hanya baca'], '422' => ['description' => 'Validasi gagal']]],
                ],
                '/sales/{id}' => ['get' => ['summary' => 'Detail penjualan dan struk', 'security' => $secured, 'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'uuid']]], 'responses' => $ok('Detail penjualan') + ['404' => ['description' => 'Tidak ditemukan']]]],
                '/reports/summary' => ['get' => ['summary' => 'Ringkasan penjualan dan piutang per periode', 'security' => $secured, 'parameters' => [['name' => 'from', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date']], ['name' => 'to', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date']]], 'responses' => $ok('Ringkasan')]],
            ],
        ];
    }
}
