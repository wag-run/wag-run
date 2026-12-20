// The address check the Browse node's proxy runs before connecting.
// Mirrors App\\Support\\NetworkGuard: a host may be reached unless one of its
// addresses is internal and neither the host nor that address is on the
// workspace's allowlist. Returns the first address, to connect to.

import dns from 'node:dns/promises';
import net from 'node:net';

export function makeGuard(internalRanges, allowlist, lookup = (host) => dns.lookup(host, { all: true, verbatim: true }), neverAllowed = []) {
    const internal = blockListOf(internalRanges);
    const metadata = blockListOf(neverAllowed);
    const allowedAddresses = blockListOf(allowlist.filter((entry) => net.isIP(entry.split('/')[0])));
    const allowedHosts = allowlist.filter((entry) => !net.isIP(entry.split('/')[0]));

    const hostAllowed = (host) => allowedHosts.some((entry) => (entry.startsWith('*.') ? host.endsWith(entry.slice(1)) : host === entry));

    return async (rawHost) => {
        const host = rawHost.toLowerCase().replace(/^\[|\]$/g, '').replace(/\.$/, '');
        let addresses;

        try {
            addresses = net.isIP(host) ? [host] : (await lookup(host)).map((entry) => entry.address);
        } catch {
            throw new Error(`Could not resolve host ${host}.`);
        }

        if (addresses.length === 0) {
            throw new Error(`Could not resolve host ${host}.`);
        }

        for (const raw of addresses) {
            const ip = unmapped(raw);
            const family = net.isIP(ip) === 6 ? 'ipv6' : 'ipv4';

            if (metadata.check(ip, family)) {
                throw new Error(`The host ${host} resolves to the internal address ${ip}, which no allowlist can open.`);
            }

            if (internal.check(ip, family) && !hostAllowed(host) && !allowedAddresses.check(ip, family)) {
                throw new Error(`The host ${host} resolves to the internal address ${ip}, which isn't on the workspace's allowlist.`);
            }
        }

        return addresses[0];
    };
}

// An IPv6 address that carries an IPv4 one, as that IPv4 address, so it is
// checked against the IPv4 ranges: an IPv4-mapped address, such as
// ::ffff:10.0.0.1, or a NAT64 one, such as 64:ff9b::a00:1, which a DNS64
// resolver on an IPv6-only network returns for a host that only has IPv4.
// The URL parser writes the address in one canonical form first, so every
// spelling of the same address matches.
export function unmapped(ip) {
    if (net.isIP(ip) !== 6) {
        return ip;
    }

    const canonical = new URL(`http://[${ip}]`).hostname.slice(1, -1);
    const embedded = canonical.match(/^::ffff:([0-9a-f]{1,4}):([0-9a-f]{1,4})$/) ?? canonical.match(/^64:ff9b::(?:([0-9a-f]{1,4}):)?([0-9a-f]{1,4})?$/);

    if (!embedded) {
        return ip;
    }

    const high = parseInt(embedded[1] ?? '0', 16);
    const low = parseInt(embedded[2] ?? '0', 16);

    return [high >> 8, high & 255, low >> 8, low & 255].join('.');
}

// Node checks an IPv4 address against IPv6 rules as if it were mapped, so a
// rule for ::ffff:0:0/96 would match every IPv4 address. Mapped addresses
// are turned into IPv4 by unmapped() instead, and such rules are left out.
function blockListOf(entries) {
    const list = new net.BlockList();

    for (const entry of entries) {
        const [address, prefix] = entry.split('/');
        const family = net.isIP(address) === 6 ? 'ipv6' : 'ipv4';

        if (!net.isIP(address) || /^::ffff:/i.test(address)) {
            continue;
        }

        prefix === undefined ? list.addAddress(address, family) : list.addSubnet(address, Number(prefix), family);
    }

    return list;
}
