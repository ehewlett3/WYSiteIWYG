// WYSite 2.0 browser checks.
//
//   node edit/tests/browser/run.mjs [name-filter]
//
// For every *.check.mjs next to this file the runner builds a throwaway site (a copy of edit/ without tests,
// installed and seeded by seed-site.php), serves it with `php -S` on a free port, runs the check against it in
// headless Chromium and removes the site again. A check is `export default async ({ browser, site, here }) => problems[]`.
// A problem carrying a `known` string is a documented app bug: it is printed but does not fail the run.
//
// Environment:
//   WYSITE_PLAYWRIGHT          path to a playwright / playwright-core package (tried first)
//   WYSITE_BROWSER_PORT_BASE   first port to try for the PHP server (default: any free port)
//   WYSITE_BROWSER_TMP         where throwaway sites go (default: the OS temp directory)
//   WYSITE_BROWSER_KEEP=1      keep the throwaway sites for inspection
//   PHP                        php binary (default: php)
import { execFileSync, spawn } from "node:child_process";
import { cpSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { createServer } from "node:net";
import { tmpdir } from "node:os";
import { dirname, join, sep } from "node:path";
import { fileURLToPath } from "node:url";
import { createRequire } from "node:module";

const here = dirname(fileURLToPath(import.meta.url));
const editSource = join(here, "..", "..");
const php = process.env.PHP || "php";
const require = createRequire(import.meta.url);

/** $WYSITE_PLAYWRIGHT, then a local playwright / playwright-core, then the translate project's copy on the dev machine. */
function loadPlaywright() {
  const candidates = [process.env.WYSITE_PLAYWRIGHT, "playwright", "playwright-core", "/var/www/html/translate/node_modules/playwright-core"];
  const tried = [];
  for (const candidate of candidates.filter(Boolean)) {
    try {
      const mod = require(candidate);
      if (mod.chromium) return mod.chromium;
    } catch (error) {
      tried.push(`${candidate}: ${String(error.message).split("\n")[0]}`);
    }
  }
  throw new Error(`Playwright not found. Run \`npm install --no-save playwright@1 && npx playwright install chromium\` in edit/tests/browser, or set WYSITE_PLAYWRIGHT.\n  ${tried.join("\n  ")}`);
}

async function freePort(base) {
  for (let port = base || 0; ; port++) {
    const probe = createServer();
    const ok = await new Promise((resolve) => {
      probe.once("error", () => resolve(false));
      probe.listen(port, "127.0.0.1", () => resolve(true));
    });
    if (ok) {
      const bound = probe.address().port;
      await new Promise((resolve) => probe.close(resolve));
      return bound;
    }
    if (!base || port > base + 200) throw new Error("No free port");
  }
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/** A disposable installed site served by php -S. */
async function createSite(tmpBase, release) {
  const root = mkdtempSync(join(tmpBase, "wysite-browser-"));
  if (release) {
    execFileSync(php, ["-r", '$z = new ZipArchive(); if ($z->open($argv[1]) !== true || !$z->extractTo($argv[2])) exit(1);', join(editSource, "../dist/wysite.zip"), root]);
  } else {
    // Copy the app as the release zip ships it: no tests, and none of this checkout's own runtime state.
    const tests = join(editSource, "tests");
    const storage = join(editSource, "storage");
    cpSync(editSource, join(root, "edit"), {
      recursive: true,
      filter: (src) => src !== tests && !src.startsWith(tests + sep) && (!src.startsWith(storage + sep) || src === join(storage, "config.php")),
    });
  }
  const sessions = mkdtempSync(join(tmpBase, "wysite-browser-sessions-"));
  const seed = release ? null : JSON.parse(execFileSync(php, [join(here, "seed-site.php"), root], { encoding: "utf8" }));
  const port = await freePort(Number(process.env.WYSITE_BROWSER_PORT_BASE) || 0);
  const url = `http://127.0.0.1:${port}`;
  const log = [];
  const server = spawn(php, ["-d", `session.save_path=${sessions}`, "-S", `127.0.0.1:${port}`, "-t", root], { stdio: ["ignore", "ignore", "pipe"] });
  server.stderr.on("data", (chunk) => log.push(String(chunk)));
  for (let i = 0; i < 100; i++) {
    try {
      if ((await fetch(`${url}/edit/assets/studio.css`)).ok) break;
    } catch {
      await sleep(50);
    }
    if (i === 99) throw new Error(`php -S did not start on ${url}\n${log.join("")}`);
  }

  const site = {
    root, url, port, seed, serverLog: log,
    read: (rel) => readFileSync(join(root, rel), "utf8"),
    write: (rel, contents) => writeFileSync(join(root, rel), contents),
    exists: (rel) => existsSync(join(root, rel)),
    /** A browser context signed in as the seeded admin. */
    async loginContext(browser, options = {}) {
      const context = await browser.newContext(options);
      const form = await context.request.get(`${url}/edit/index.php?action=login`);
      const token = (await form.text()).match(/name="csrf_token" value="([^"]+)"/)?.[1];
      if (!token) throw new Error("Login form has no CSRF token");
      const res = await context.request.post(`${url}/edit/index.php?action=login-submit`, {
        form: { csrf_token: token, username: seed.user, password: seed.password },
        maxRedirects: 0,
      });
      const location = res.headers().location || "";
      if (res.status() < 300 || res.status() > 399 || !location.includes("action=pages")) throw new Error(`Login failed (HTTP ${res.status()} to ${location})`);
      return context;
    },
    previewUrl: (path) => `${url}/edit/index.php?action=preview&path=${encodeURIComponent(path)}`,
    async close() {
      if (server.exitCode === null) {
        const stopped = new Promise((resolve) => server.once("exit", resolve));
        server.kill();
        await stopped;
      }
      if (!process.env.WYSITE_BROWSER_KEEP) {
        rmSync(root, { recursive: true, force: true });
        rmSync(sessions, { recursive: true, force: true });
      }
    },
  };
  return site;
}

const chromium = loadPlaywright();
const filter = process.argv[2] || "";
const files = readdirSync(here).filter((name) => name.endsWith(".check.mjs") && name.includes(filter)).sort();
const tmpBase = process.env.WYSITE_BROWSER_TMP || tmpdir();
mkdirSync(tmpBase, { recursive: true });

const browser = await chromium.launch();
const failures = [];
const known = [];
let ran = 0;
try {
  for (const file of files) {
    const started = Date.now();
    let site = null;
    let problems;
    try {
      const mod = await import(join(here, file));
      // A check that only needs fixtures served by page.route() opts out of the site with `export const needsSite = false`.
      if (mod.needsSite !== false) site = await createSite(tmpBase, mod.release);
      problems = await mod.default({ browser, site, here });
    } catch (error) {
      problems = [{ check: "check crashed", message: String(error.stack || error) }];
    } finally {
      await site?.close();
    }
    const hard = problems.filter((p) => !p.known);
    known.push(...problems.filter((p) => p.known).map((p) => ({ suite: file, ...p })));
    failures.push(...hard.map((p) => ({ suite: file, ...p })));
    ran++;
    console.log(`${hard.length ? "FAIL" : "ok  "} ${file} (${((Date.now() - started) / 1000).toFixed(1)}s)${problems.length - hard.length ? `, ${problems.length - hard.length} known failure(s)` : ""}`);
  }
} finally {
  await browser.close();
}

for (const entry of known) console.warn(`KNOWN FAILURE ${JSON.stringify(entry)}`);
if (failures.length) {
  console.error(`${failures.length} browser check(s) failed:`);
  for (const failure of failures) console.error(JSON.stringify(failure));
  process.exit(1);
}
console.log(`Browser checks passed (${ran} suites${known.length ? `, ${known.length} known failure(s)` : ""}).`);
