// Drives Chrome for the Browse node. PHP starts this script, writes one
// job as JSON on stdin, and reads one result as JSON on stdout:
//
//   { ok: true, url, title, html, screenshot }   or
//   { ok: false, error, step, url, title, screenshot }
//
// Chrome is launched from `executable`, or reached at `endpoint` (a ws://
// address, or an http:// address whose /json/version names one). Either way
// every request the page makes goes through a proxy run here, which refuses
// internal addresses that aren't on the workspace's allowlist, the same rule
// the HTTP call follows, and connects to the address it checked.

import { randomBytes } from 'node:crypto';
import dns from 'node:dns/promises';
import http from 'node:http';
import net from 'node:net';
import puppeteer from 'puppeteer-core';

const SETTLE_MS = 500;
const SETTLE_TIMEOUT_MS = 5000;
const MAX_WAIT_SECONDS = 60;

const job = JSON.parse(await readStdin());
const deadline = Date.now() + job.timeoutMs;
let browser = null;
let context = null;
let page = null;
let proxy = null;
let blocked = null;

try {
    proxy = await startProxy(job);
    ({ browser, context } = await openBrowser(job, proxy));
    page = await context.newPage();

    if (proxy.username) {
        await page.authenticate({ username: proxy.username, password: proxy.password });
    }

    await page.setViewport({ width: 1280, height: 800 });

    const steps = [{ action: 'go_to', url: job.url }, ...job.steps];

    for (const [index, step] of steps.entries()) {
        try {
            await runStep(page, step);
        } catch (error) {
            if (error?.name === 'TimeoutError' && step.selector) {
                error = new Error(`Nothing matching ${step.selector} appeared in time.`);
            }

            await finish({ ok: false, step: index, error: describe(error) });
        }
    }

    await finish({ ok: true });
} catch (error) {
    await finish({ ok: false, error: describe(error) });
}

async function runStep(page, step) {
    const timeout = remaining();
    page.setDefaultTimeout(timeout);
    page.setDefaultNavigationTimeout(timeout);

    switch (step.action) {
        case 'go_to':
            requireWebAddress(step.url);
            await page.goto(step.url, { waitUntil: 'load' });
            break;
        case 'click':
            await page.locator(step.selector).click();
            break;
        case 'type':
            await page.locator(step.selector).fill(String(step.text ?? ''));
            break;
        case 'select':
            await page.locator(step.selector).wait();
            await page.select(step.selector, String(step.value ?? ''));
            break;
        case 'press':
            await page.keyboard.press(step.key);
            break;
        case 'wait_for':
            await page.locator(step.selector).wait();
            break;
        case 'scroll':
            await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
            break;
        case 'wait':
            await sleep(Math.min(Math.max(Number(step.seconds) || 0, 0), MAX_WAIT_SECONDS) * 1000);
            break;
        default:
            throw new Error(`Unknown step "${step.action}".`);
    }

    // Let whatever the step started, such as a navigation or a fetch, finish.
    await page.waitForNetworkIdle({ idleTime: SETTLE_MS, timeout: Math.min(SETTLE_TIMEOUT_MS, remaining()) }).catch(() => {});
}

async function openBrowser(job, proxy) {
    if (job.endpoint) {
        const browser = await puppeteer.connect(await connectOptions(job.endpoint));
        const context = await browser.createBrowserContext({ proxyServer: proxy.server, proxyBypassList: ['<-loopback>'] });

        return { browser, context };
    }

    const browser = await puppeteer.launch({
        executablePath: job.executable,
        headless: true,
        args: [
            `--proxy-server=${proxy.server}`,
            '--proxy-bypass-list=<-loopback>',
            '--disable-quic',
            '--force-webrtc-ip-handling-policy=disable_non_proxied_udp',
            '--disable-dev-shm-usage',
            ...(job.sandbox ? [] : ['--no-sandbox']),
        ],
    });

    return { browser, context: browser.defaultBrowserContext() };
}

// Chrome's DevTools address answers only to an IP address or localhost as
// the host, so a name such as browser:9222 is looked up first.
async function connectOptions(endpoint) {
    const address = new URL(endpoint);

    if (address.protocol === 'ws:' || address.protocol === 'wss:') {
        return { browserWSEndpoint: endpoint };
    }

    if (!net.isIP(address.hostname) && address.hostname !== 'localhost') {
        const { address: ip } = await dns.lookup(address.hostname);
        address.hostname = ip.includes(':') ? `[${ip}]` : ip;
    }

    return { browserURL: address.toString() };
}

async function finish(result) {
    if (page) {
        const final = { url: page.url(), title: await page.title().catch(() => null) };

        if (result.ok) {
            final.html = await page.content();
        }

        if (job.screenshot) {
            final.screenshot = await page.screenshot({ type: 'png', fullPage: true, encoding: 'base64' }).catch(() => null);
        }

        result = { ...final, ...result };
    }

    // A page the proxy refused fails with Chrome's net::ERR_ code; say why.
    if (!result.ok && blocked && /net::ERR_/.test(result.error)) {
        result.error = blocked;
    }

    process.stdout.write(JSON.stringify(result));

    await Promise.race([closeBrowser(), sleep(5000)]);
    proxy?.server && proxy.close();
    process.exit(0);
}

async function closeBrowser() {
    if (job.endpoint) {
        await context?.close().catch(() => {});
        await browser?.disconnect().catch(() => {});
    } else {
        await browser?.close().catch(() => {});
    }
}

/* ------------------------------------------------------------------------
 * The proxy every page request goes through.
 * --------------------------------------------------------------------- */

async function startProxy(job) {
    const guard = makeGuard(job.internalRanges, job.allowlist);
    // A browser in another container reaches the proxy over the network, so
    // it listens there and asks for a password made for this run.
    const remote = Boolean(job.endpoint);
    const username = remote ? 'wag' : null;
    const password = remote ? randomBytes(24).toString('hex') : null;
    const expected = remote ? 'Basic ' + Buffer.from(`${username}:${password}`).toString('base64') : null;

    const authorized = (req) => !remote || req.headers['proxy-authorization'] === expected;

    const refuse = (error) => {
        blocked ??= error.message;
    };

    const server = http.createServer(async (req, res) => {
        if (!authorized(req)) {
            res.writeHead(407, { 'Proxy-Authenticate': 'Basic realm="wag"' }).end();
            return;
        }

        try {
            const target = new URL(req.url);

            if (target.protocol !== 'http:') {
                throw new Error(`Only http and https addresses can be opened, not ${target.protocol}`);
            }

            const ip = await guard(target.hostname);
            const headers = { ...req.headers };
            delete headers['proxy-authorization'];
            delete headers['proxy-connection'];

            const upstream = http.request({ host: ip, port: target.port || 80, path: target.pathname + target.search, method: req.method, headers }, (response) => {
                res.writeHead(response.statusCode, response.headers);
                response.pipe(res);
            });
            upstream.on('error', () => res.destroy());
            req.pipe(upstream);
        } catch (error) {
            // Drop the connection, so the page fails to load rather than
            // showing an error page that a step could mistake for the site.
            refuse(error);
            req.socket.destroy();
        }
    });

    server.on('connect', async (req, socket, head) => {
        socket.on('error', () => {});

        if (!authorized(req)) {
            socket.end('HTTP/1.1 407 Proxy Authentication Required\r\nProxy-Authenticate: Basic realm="wag"\r\n\r\n');
            return;
        }

        try {
            const { hostname, port } = new URL(`http://${req.url}`);
            const ip = await guard(hostname);
            const upstream = net.connect(Number(port) || 443, ip, () => {
                socket.write('HTTP/1.1 200 Connection Established\r\n\r\n');
                upstream.write(head);
                upstream.pipe(socket);
                socket.pipe(upstream);
            });
            upstream.on('error', () => socket.destroy());
        } catch (error) {
            refuse(error);
            socket.destroy();
        }
    });

    await new Promise((resolve) => server.listen(0, remote ? '0.0.0.0' : '127.0.0.1', resolve));
    const port = server.address().port;
    const host = remote ? job.proxyHost : '127.0.0.1';

    return { server: `http://${host}:${port}`, username, password, close: () => server.close() };
}

// Mirrors App\Support\NetworkGuard: a host may be reached unless one of its
// addresses is internal and neither the host nor that address is allowed.
function makeGuard(internalRanges, allowlist) {
    const internal = blockListOf(internalRanges);
    const allowedAddresses = blockListOf(allowlist.filter((entry) => net.isIP(entry.split('/')[0])));
    const allowedHosts = allowlist.filter((entry) => !net.isIP(entry.split('/')[0]));

    const hostAllowed = (host) => allowedHosts.some((entry) => (entry.startsWith('*.') ? host.endsWith(entry.slice(1)) : host === entry));

    return async (rawHost) => {
        const host = rawHost.toLowerCase().replace(/^\[|\]$/g, '').replace(/\.$/, '');
        let addresses;

        try {
            addresses = net.isIP(host) ? [host] : (await dns.lookup(host, { all: true, verbatim: true })).map((entry) => entry.address);
        } catch {
            throw new Error(`Could not resolve host ${host}.`);
        }

        for (const raw of addresses) {
            const ip = raw.replace(/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i, '$1');
            const family = net.isIP(ip) === 6 ? 'ipv6' : 'ipv4';

            if (internal.check(ip, family) && !hostAllowed(host) && !allowedAddresses.check(ip, family)) {
                throw new Error(`The host ${host} resolves to the internal address ${ip}, which isn't on the workspace's allowlist.`);
            }
        }

        return addresses[0];
    };
}

function blockListOf(entries) {
    const list = new net.BlockList();

    for (const entry of entries) {
        const [address, prefix] = entry.split('/');
        const family = net.isIP(address) === 6 ? 'ipv6' : 'ipv4';

        if (!net.isIP(address)) {
            continue;
        }

        prefix === undefined ? list.addAddress(address, family) : list.addSubnet(address, Number(prefix), family);
    }

    return list;
}

/* ------------------------------------------------------------------------
 * Helpers
 * --------------------------------------------------------------------- */

function requireWebAddress(url) {
    let protocol;

    try {
        protocol = new URL(url).protocol;
    } catch {
        throw new Error(`"${url}" is not a full address, such as https://example.com.`);
    }

    if (protocol !== 'http:' && protocol !== 'https:') {
        throw new Error(`Only http and https addresses can be opened, not ${protocol}`);
    }
}

function remaining() {
    return Math.max(1000, deadline - Date.now());
}

function describe(error) {
    const message = String(error?.message ?? error).split('\n')[0];

    if (/No usable sandbox/i.test(message)) {
        return `${message} Set BROWSER_SANDBOX=false where Chrome can't use its sandbox, such as in some containers.`;
    }

    return message;
}

function sleep(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

async function readStdin() {
    const chunks = [];

    for await (const chunk of process.stdin) {
        chunks.push(chunk);
    }

    return Buffer.concat(chunks).toString('utf8');
}
