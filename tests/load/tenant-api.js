import http from 'k6/http';
import { check, sleep } from 'k6';

const baseUrl = __ENV.BASE_URL;
const email = __ENV.DEMO_EMAIL;
const password = __ENV.DEMO_PASSWORD;

export const options = {
    vus: 5,
    duration: '1m',
    thresholds: {
        http_req_failed: ['rate<0.01'],
        http_req_duration: ['p(95)<1000'],
    },
};

export function setup() {
    if (!baseUrl || !email || !password) {
        throw new Error('Set BASE_URL, DEMO_EMAIL and DEMO_PASSWORD for the load test.');
    }

    const response = http.post(
        `${baseUrl}/api/auth/login`,
        JSON.stringify({ email, password, device_name: 'k6-readonly-check' }),
        { headers: { 'Content-Type': 'application/json' } },
    );
    check(response, { 'demo login succeeds': (result) => result.status === 200 });

    if (response.status !== 200) {
        throw new Error(`Demo login failed with HTTP ${response.status}.`);
    }

    return { token: response.json('token') };
}

export default function (data) {
    const response = http.get(`${baseUrl}/api/sync/pull`, {
        headers: { Authorization: `Bearer ${data.token}` },
    });
    check(response, {
        'catalog sync succeeds': (result) => result.status === 200,
        'catalog response has sync timestamp': (result) => Boolean(result.json('synced_at')),
    });
    sleep(1);
}
