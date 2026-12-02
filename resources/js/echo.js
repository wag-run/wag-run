import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

/**
 * Live updates over WebSockets. The settings come from the page, not the
 * build, because one built image serves every install: the page names the
 * key, and the socket is on the host the browser is already on, where the
 * web server forwards /ws to Reverb.
 */
const settings = document.querySelector('meta[name="wag-reverb"]');

if (settings) {
    const { key, path, port } = JSON.parse(settings.content);
    const secure = window.location.protocol === 'https:';
    const pagePort = Number(window.location.port) || (secure ? 443 : 80);

    window.Pusher = Pusher;
    window.Echo = new Echo({
        broadcaster: 'reverb',
        key,
        wsHost: window.location.hostname,
        wsPort: port ?? pagePort,
        wssPort: port ?? pagePort,
        wsPath: path ?? '',
        forceTLS: secure,
        enabledTransports: ['ws', 'wss'],
    });
}
