'use strict';

const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { createRequire } = require('module');
const { validatePolicy, resolveTolerance, meetsFloor, effectiveFloorPercent } = require('./policy');

const METRICS = ['lines', 'branches', 'functions', 'statements'];

function metric(covered, total) {
  if (!Number.isInteger(total) || !Number.isInteger(covered) || covered < 0 || total < covered) {
    throw new Error('Invalid coverage counts');
  }
  return { covered, total, pct: total === 0 ? null : Math.floor(10000 * covered / total) / 100 };
}

function relativeSource(root, filename) {
  const relative = path.relative(fs.realpathSync(root), fs.realpathSync(filename)).split(path.sep).join('/');
  if (!relative || relative.startsWith('../') || path.isAbsolute(relative)) {
    throw new Error(`Coverage source outside snapshot: ${filename}`);
  }
  return relative;
}

function normalizeJs(raw, root) {
  const { createFileCoverage } = createRequire(path.join(root, 'package.json'))('istanbul-lib-coverage');
  return Object.entries(raw).map(([filename, data]) => {
    const coverage = createFileCoverage(data);
    const summary = coverage.toSummary().toJSON();
    const lines = coverage.getLineCoverage();
    return {
      path: relativeSource(root, filename),
      lines,
      metrics: Object.fromEntries(METRICS.map(key => [key, metric(summary[key].covered, summary[key].total)])),
    };
  }).sort((a, b) => a.path.localeCompare(b.path));
}

function summarize(files) {
  return Object.fromEntries(METRICS.map(key => [key, metric(
    files.reduce((sum, file) => sum + file.metrics[key].covered, 0),
    files.reduce((sum, file) => sum + file.metrics[key].total, 0),
  )]));
}

function modulesFor(files, groups) {
  return Object.fromEntries(Object.entries(groups).map(([name, group]) => [
    name, summarize(files.filter(file => group.path === './' || file.path.startsWith(group.path))),
  ]));
}

function assessFloors(result, groups, policy = { [result.language]: groups }) {
  validatePolicy(policy);
  const violations = [];
  for (const [name, group] of Object.entries(groups)) {
    if (!result.modules?.[name]) throw new Error(`Coverage omitted module ${name}.`);
    for (const [key, floor] of Object.entries(group.floors)) {
      const tolerance = resolveTolerance(policy, result.language, name, key);
      const actual = result.modules[name][key];
      if (!meetsFloor(actual, floor, tolerance.floorBasisPoints)) {
        violations.push({
          language: result.language,
          variant: result.variant ?? null,
          module: name,
          metric: key,
          actual: { ...actual },
          floor: typeof floor === 'number' ? floor : { ...floor },
          tolerance,
          effectiveMinimumPercent: effectiveFloorPercent(floor, tolerance.floorBasisPoints),
        });
      }
    }
  }
  return violations;
}

function enforce(result, groups, policy = { [result.language]: groups }) {
  const errors = assessFloors(result, groups, policy).map(finding =>
    `${finding.language}/${finding.variant || 'default'} ${finding.module}.${finding.metric}: ${finding.actual.pct ?? 'n/a'} < ${finding.effectiveMinimumPercent ?? 'empty'} (floor margin ${finding.tolerance.floorBasisPoints / 100} pp)`);
  if (errors.length) throw new Error(`Coverage thresholds failed:\n${errors.join('\n')}`);
}

function validateFiles(files) {
  if (!Array.isArray(files) || files.length === 0) throw new Error('Coverage contains no source files');
  const seen = new Set();
  for (const file of files) {
    if (seen.has(file.path) || !file.path || file.path.startsWith('../') || path.isAbsolute(file.path)) {
      throw new Error(`Invalid or duplicate coverage source: ${file.path}`);
    }
    seen.add(file.path);
    for (const key of METRICS) metric(file.metrics[key].covered, file.metrics[key].total);
    for (const [line, hits] of Object.entries(file.lines)) {
      if (!/^\d+$/.test(line) || Number(line) < 1 || !Number.isFinite(hits) || hits < 0) {
        throw new Error(`Invalid coverage line: ${file.path}:${line}`);
      }
    }
  }
}

function sourceInventory(root, language, groups, snapshotEntries) {
  // Only the original base tree can prove that a candidate policy root did not
  // exist. Current filesystem absence alone must never authorize omitted input.
  const manifest = language === 'php' && snapshotEntries !== undefined ? snapshotEntries.map(entry => entry.name) : null;
  const files = [];
  const includesSource = relative => language === 'js'
    ? /\.(js|ts)$/.test(relative) && !/\.(min\.js|bundle\.js|d\.ts)$/.test(relative)
    : relative.endsWith('.php') && path.posix.basename(relative) !== 'index.php';
  const visit = directory => {
    for (const entry of fs.readdirSync(path.join(root, directory), { withFileTypes: true })) {
      const relative = path.posix.join(directory, entry.name);
      if (entry.isDirectory()) visit(relative);
      else if (includesSource(relative)) files.push(relative);
    }
  };
  const roots = language === 'js' ? ['assets/js', 'packages/narciso'] : Object.values(groups).filter(group => group.path !== './').map(group => group.path);
  for (const directory of roots) {
    const relative = path.posix.normalize(directory).replace(/\/$/, '');
    const contains = name => name === relative || name.startsWith(`${relative}/`);
    if (manifest && !manifest.some(contains) && !fs.lstatSync(path.join(root, relative), { throwIfNoEntry: false })) {
      // A missing ancestor is acceptable only if it was also absent in Git.
      // lstat/readdir errors for expected ancestors or existing roots propagate.
      const parts = relative.split('/');
      for (let count = 1; count < parts.length; count++) {
        const ancestor = parts.slice(0, count).join('/');
        if (manifest.some(name => name === ancestor || name.startsWith(`${ancestor}/`))) fs.lstatSync(path.join(root, ancestor));
      }
      continue;
    }
    visit(directory);
  }
  const inventory = [...new Set(files)].sort();
  if (manifest) {
    const expected = manifest.filter(name => includesSource(name) && roots.some(directory => name.startsWith(`${path.posix.normalize(directory).replace(/\/$/, '')}/`)));
    validateInventory(inventory.map(filename => ({ path: filename })), expected);
  }
  return inventory;
}

function validateInventory(files, expected) {
  const measured = new Set(files.map(file => file.path));
  const missing = expected.filter(file => !measured.has(file));
  const extra = files.filter(file => !expected.includes(file.path));
  if (missing.length || extra.length) throw new Error(`Coverage inventory mismatch; missing: ${missing.join(', ')}; unexpected: ${extra.map(file => file.path).join(', ')}`);
}

function hashFiles(root, filenames) {
  const hash = crypto.createHash('sha256');
  for (const filename of filenames.slice().sort()) {
    hash.update(filename).update('\0').update(fs.readFileSync(path.join(root, filename))).update('\0');
  }
  return hash.digest('hex');
}

module.exports = { METRICS, metric, relativeSource, normalizeJs, summarize, modulesFor, assessFloors, enforce, validateFiles, sourceInventory, validateInventory, hashFiles };
