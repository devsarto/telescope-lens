// The page that sends a test error, see Script.php. It comes before page.js, so that it sees what that one sends.
const sending = window.fetch.bind(window);
let isWaiting = false;

function say(text) {
    isWaiting = false;
    document.getElementById('result').textContent = text;
}

const nginx = 'Something in front of PHP does not pass it on to lensd: the lines for nginx are missing, or are not in the server block of this domain. "php artisan lens:browser" shows them.';
const stopped = 'lensd does not answer. Start it, and look at what "php artisan lens:browser" says.';

async function explain(response) {
    const text = await response.clone().text();
    if (response.ok && text === '{}') {
        return 'It arrived. It is on the dashboard of Lens, under Issues: "A test error from a browser".';
    }
    if (response.status === 403 && text.startsWith('origin not allowed')) {
        return `lensd does not take errors from ${location.origin}. ${forOrigin()}`;
    }
    if (response.status === 403 && text.startsWith('unknown key')) {
        return 'lensd has another key than this page. Run "php artisan lens:install", which restarts it with the settings of now.';
    }
    if (response.status === 429) {
        return 'This works, but too many errors came from your address in this minute. Try it again in a minute.';
    }
    if (response.status >= 500) {
        return `The answer was ${response.status}. ${stopped}`;
    }

    return `The answer was ${response.status}, and it is not from lensd. ${nginx}`;
}

function forOrigin() {
    return `Set APP_URL to this address, or add it to LENS_BROWSER_ORIGINS=${location.origin} in .env, and run "php artisan lens:install".`;
}

/** Of another domain a page sees only that it failed. Whether anybody answers can still be asked. */
async function explainFailure(url, error) {
    if (error.name === 'TimeoutError') {
        return `No answer came in time. ${stopped}`;
    }
    if (new URL(url).origin === location.origin) {
        return `It could not be sent: ${error.message}.`;
    }
    try {
        await sending(url, { method: 'POST', mode: 'no-cors', body: '{}\n' });
    } catch {
        return `Nothing answers at ${new URL(url).origin}. ${stopped}`;
    }

    return `lensd answers, but does not take errors from ${location.origin}. ${forOrigin()}`;
}

window.fetch = async (url, options) => {
    try {
        const response = await sending(url, options);
        if (isWaiting) {
            say(await explain(response));
        }

        return response;
    } catch (error) {
        if (isWaiting) {
            say(await explainFailure(url, error));
        }
        throw error;
    }
};

document.addEventListener('securitypolicyviolation', (event) => {
    say(`The Content-Security-Policy of this application does not allow ${event.blockedURI} (${event.effectiveDirective}). Add it there.`);
});

document.addEventListener('DOMContentLoaded', () => {
    document.getElementById('send').addEventListener('click', () => {
        if (document.getElementById('lens-browser')) {
            say('The script of Lens did not run: page.js was not loaded. The console of this browser says why.');

            return;
        }
        say('Sending…');
        isWaiting = true;
        setTimeout(() => isWaiting && say('Nothing was sent. An extension of this browser may stop it: try it in a private window.'), 15_000);
        throw new Error('A test error from a browser');
    });
});
