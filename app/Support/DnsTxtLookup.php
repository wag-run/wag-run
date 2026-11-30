<?php

namespace App\Support;

/**
 * Reads a DNS name's TXT records, for verifying that an organization controls
 * an email domain. Kept in its own class so tests can swap it out.
 */
class DnsTxtLookup
{
    /**
     * @return list<string>|null the records, or null when the lookup itself
     *                           failed, so a DNS outage isn't mistaken for a
     *                           missing record
     */
    public function records(string $name): ?array
    {
        $records = @dns_get_record($name, DNS_TXT);

        if (! is_array($records)) {
            return null;
        }

        return array_values(array_filter(array_map(
            fn (array $record): ?string => isset($record['txt']) ? (string) $record['txt'] : null,
            $records,
        )));
    }
}
