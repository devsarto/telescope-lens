// A page of an imaginary shop. All names, numbers and secrets here are made up.
import * as Sentry from '@sentry/browser';

const { dsn, api } = window.shop;

Sentry.init({
    dsn,
    release: '1.4.0',
    environment: 'production',
    integrations: [Sentry.browserTracingIntegration()],
    tracesSampleRate: 1,
    tracePropagationTargets: [api],
});
Sentry.setUser({ id: '42', email: 'ada@example.com', username: 'ada', ip_address: '203.0.113.7' });

function payOrder(order) {
    return order.lines.total;
}

async function findStock(store) {
    throw new ReferenceError(`the store ${store} did not answer`, { cause: new SyntaxError('half an answer') });
}

async function visit() {
    console.warn('signed in as ada@example.com');
    history.pushState({}, '', '/checkout?coupon=made-up-secret');
    // After pushState, which can begin a new trace: only what comes after it surely has the trace of the errors.
    await fetch(`${api}/orders/7?token=made-up-secret`);

    const pay = document.querySelector('#pay');
    pay.addEventListener('click', () => payOrder({}));
    pay.click();

    setTimeout(() => Promise.reject(new RangeError('no stock left for ada@example.com')), 50);
    setTimeout(() => {
        const cause = new TypeError('https://shop.example.com/api/pay?key=made-up-secret did not answer');
        Sentry.captureException(new Error('payment failed', { cause }));
    }, 100);
    setTimeout(() => Sentry.captureMessage('the visitor left the checkout'), 150);
    // The browser makes an AggregateError of these, without a place of its own.
    setTimeout(() => Promise.any([findStock('north'), findStock('south')]), 200);
}

visit();
