<?php

namespace App\Support;

/** Pembungkus pencarian DNS agar bisa diganti saat pengujian. */
class DnsLookup
{
    /** @return list<string> */
    public function txt(string $host): array
    {
        return array_map(fn ($record) => (string) ($record['txt'] ?? ''), $this->records($host, DNS_TXT));
    }

    /** @return list<string> */
    public function cname(string $host): array
    {
        return array_map(fn ($record) => strtolower(rtrim((string) ($record['target'] ?? ''), '.')), $this->records($host, DNS_CNAME));
    }

    /** @return list<string> */
    public function a(string $host): array
    {
        return array_map(fn ($record) => (string) ($record['ip'] ?? ''), $this->records($host, DNS_A));
    }

    /** @return list<array<string, mixed>> */
    private function records(string $host, int $type): array
    {
        $records = @dns_get_record($host, $type);

        return is_array($records) ? $records : [];
    }
}
