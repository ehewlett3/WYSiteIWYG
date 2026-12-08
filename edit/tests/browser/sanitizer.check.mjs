// Browser-verified sanitizer check (ported from 1.x). Every mXSS vector goes through the real PHP sanitizer and the
// output is loaded in Chromium: no dialog may open and no script or event-handler attribute may exist in the live DOM.
import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { join } from "node:path";

export const needsSite = false;

export default async function ({ browser, here }) {
  const problems = [];
  const vectorsFile = join(here, "fixtures", "mxss-vectors.txt");
  const lines = readFileSync(vectorsFile, "utf8").split("\n").filter(Boolean);
  const outputs = JSON.parse(execFileSync(process.env.PHP || "php", [join(here, "sanitize.php"), vectorsFile]).toString());
  if (outputs.length !== lines.length) return [{ check: "sanitize.php returns one output per vector", vectors: lines.length, outputs: outputs.length }];

  const page = await browser.newPage();
  let fired = false;
  page.on("dialog", async (dialog) => {
    fired = true;
    await dialog.dismiss();
  });
  for (let i = 0; i < lines.length; i++) {
    fired = false;
    await page.setContent(`<!doctype html><html><body>${outputs[i]}</body></html>`);
    await page.waitForTimeout(60);
    const live = await page.evaluate(() => {
      const handlers = [];
      for (const el of document.querySelectorAll("*")) {
        for (const attr of el.attributes) {
          if (attr.name.toLowerCase().startsWith("on")) handlers.push(`${el.localName}[${attr.name}]`);
        }
      }
      return { scripts: document.scripts.length, handlers };
    });
    if (fired || live.scripts > 0 || live.handlers.length > 0) {
      problems.push({ check: "sanitized vector is inert in the browser", vector: JSON.stringify(lines[i]), output: outputs[i], fired, ...live });
    }
  }
  await page.close();
  return problems;
}
