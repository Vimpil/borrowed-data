// Visitors who arrive at a fixed rate, whether the pages come back or not. A slow website does not get fewer visitors.
import http from 'k6/http';
import { Counter, Trend } from 'k6/metrics';
import exec from 'k6/execution';

const PATIENCE = 5000; // A visitor leaves after this many milliseconds.
const PORTS = ['dover', 'calais', 'ostend', 'zeebrugge', 'harwich'];
const seconds = `${__ENV.SECONDS}s`;

export const options = {
  scenarios: {
    ports: { exec: 'port', executor: 'constant-arrival-rate', rate: 100, timeUnit: '1s', duration: seconds, preAllocatedVUs: 520, gracefulStop: '6s' },
    about: { exec: 'about', executor: 'constant-arrival-rate', rate: 20, timeUnit: '1s', duration: seconds, preAllocatedVUs: 110, gracefulStop: '6s' },
  },
  summaryTrendStats: ['med', 'p(95)', 'max'],
};

const metrics = {
  port: { time: new Trend('port_ms'), all: new Counter('port_all'), left: new Counter('port_left'), empty: new Counter('port_empty'), wrong: new Counter('port_wrong') },
  about: { time: new Trend('about_ms'), all: new Counter('about_all'), left: new Counter('about_left'), empty: new Counter('about_empty'), wrong: new Counter('about_wrong') },
};
const age = new Trend('age_ms');

function visit(path, m) {
  const page = http.get(`${__ENV.SITE}/${path}`, { timeout: PATIENCE });
  m.all.add(1);
  m.time.add(page.timings.duration);
  if (page.status === 0) {
    m.left.add(1);
    return null;
  }
  if (page.status !== 200) {
    m.wrong.add(1);
    return null;
  }
  return page.json();
}

export function port() {
  const said = visit(PORTS[exec.scenario.iterationInTest % PORTS.length], metrics.port);
  if (said === null) return;
  if (said.measured_at === null) {
    metrics.port.empty.add(1);
  } else {
    // The service writes down when it was asked, so the age does not depend on the code under test.
    age.add(Date.now() - said.measured_at * 1000);
  }
}

export function about() {
  visit('about', metrics.about);
}

export function handleSummary(data) {
  const all = {};
  for (const [name, metric] of Object.entries(data.metrics)) all[name] = metric.values;
  return { stdout: JSON.stringify(all) };
}
