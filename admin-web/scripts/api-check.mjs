// Fails when src/app/core/api/schema.d.ts is not exactly what openapi-typescript generates from
// ../backend/openapi/openapi.yaml (api-v1.0) — the console must never drift from the frozen contract.
import { execFileSync } from 'node:child_process';
import { readFileSync, mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const out = join(mkdtempSync(join(tmpdir(), 'api-check-')), 'schema.d.ts');
execFileSync(process.execPath, ['node_modules/openapi-typescript/bin/cli.js', '../backend/openapi/openapi.yaml', '-o', out], { stdio: 'ignore' });
const fresh = readFileSync(out, 'utf8');
const committed = readFileSync('src/app/core/api/schema.d.ts', 'utf8');
if (fresh !== committed) {
  console.error('✖ src/app/core/api/schema.d.ts is out of date with ../backend/openapi/openapi.yaml — run `npm run api:generate`.');
  process.exit(1);
}
console.log('✔ API types match openapi.yaml');
