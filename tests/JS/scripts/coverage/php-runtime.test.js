const fs = require('fs');
const os = require('os');
const path = require('path');
const { assertPhpRuntime, assertCanonicalPhpRuntime, comparablePhpRuntime, phpunitCoverageConfig, main } = require('../../../../scripts/coverage/run');
const ROOT = path.resolve(__dirname, '../../../..');

const stable = () => ({
  php: '7.4.33', xdebug: '3.1.6', mode: ['coverage'],
  opcache: {
    version: '7.4.33', enable: '1', enable_cli: '1', optimization_level: '0', file_update_protection: '0',
    file_cache: { configured: true, private: true, writable: true, foreign_entries: 0, children: true, only: false, consistency_checks: true },
  },
});

test('accepts the compiler contract used by Docker and external PHP runtimes', () => {
  expect(() => assertPhpRuntime(stable())).not.toThrow();
});

test('canonical coverage requires PHP8.4/Xdebug3.5 while preserving PHP7.4 compiler controls', () => {
  const runtime = { ...stable(), php: '8.4.28', xdebug: '3.5.0' };
  expect(() => assertCanonicalPhpRuntime(runtime)).not.toThrow();
  expect(() => assertCanonicalPhpRuntime(stable())).toThrow('PHP 8.4 with Xdebug 3.5.0');
  expect(() => assertCanonicalPhpRuntime(stable())).toThrow('For quality:push, select WOO_QUALITY_COVERAGE_PHP_DOCKER_IMAGE or WOO_QUALITY_COVERAGE_PHP;');
  expect(() => assertCanonicalPhpRuntime(stable())).toThrow('for direct collection, use --php-docker-image or COVERAGE_PHP.');
  expect(() => assertPhpRuntime(runtime)).toThrow('PHP 7.4 with Xdebug');
  expect(() => assertCanonicalPhpRuntime({ ...runtime, xdebug: '3.4.0' })).toThrow('PHP 8.4 with Xdebug 3.5.0');
  runtime.opcache.file_cache.children = false;
  expect(() => assertCanonicalPhpRuntime(runtime)).toThrow('fresh private writable OPcache file cache');
});

test('only the ephemeral compiler cache path is removed from cross-snapshot runtime identity', () => {
  const first = { php: '8.4.28', xdebug: '3.5.0', opcache: { version: '8.4.28', directives: {
    file_cache: '/tmp/woo-coverage-first', optimization_level: '0', file_cache_consistency_checks: '1',
  } } };
  const second = JSON.parse(JSON.stringify(first));
  second.opcache.directives.file_cache = '/tmp/woo-coverage-second';
  expect(comparablePhpRuntime(first)).toEqual(comparablePhpRuntime(second));
  expect(first.opcache.directives.file_cache).toBe('/tmp/woo-coverage-first');
  second.opcache.directives.optimization_level = '1';
  expect(comparablePhpRuntime(first)).not.toEqual(comparablePhpRuntime(second));
});

test('canonical source inventory excludes sentinels locally without changing legacy XML callers', () => {
  const xml = '<phpunit bootstrap="tests/bootstrap.php"><coverage><include><directory>src/SmartPix</directory></include></coverage></phpunit>';
  const options = { root: '/snapshot', bootstrap: '/snapshot/coverage/bootstrap.php', directory: '/output' };
  expect(phpunitCoverageConfig(xml, options)).toContain('<directory>/snapshot/src/SmartPix</directory>');
  const generated = phpunitCoverageConfig(xml, { ...options, inventory: ['src/SmartPix/Measured.php'] });
  expect(generated).toContain('<file>/snapshot/src/SmartPix/Measured.php</file>');
  expect(generated).not.toContain('<directory>');
  expect(generated).not.toContain('index.php');
});

test.each([
  ['cache absent', runtime => { delete runtime.opcache.file_cache; }],
  ['cache unconfigured', runtime => { runtime.opcache.file_cache.configured = false; }],
  ['cache shared with other users', runtime => { runtime.opcache.file_cache.private = false; }],
  ['cache read-only', runtime => { runtime.opcache.file_cache.writable = false; }],
  ['cache reused from an earlier collection', runtime => { runtime.opcache.file_cache.foreign_entries = 1; }],
  ['isolated children outside the collection cache', runtime => { runtime.opcache.file_cache.children = false; }],
  ['children inheritance not probed', runtime => { delete runtime.opcache.file_cache.children; }],
  ['memory cache disabled', runtime => { runtime.opcache.file_cache.only = true; }],
  ['consistency checks disabled', runtime => { runtime.opcache.file_cache.consistency_checks = false; }],
])('rejects an unusable worker cache before collecting partitions: %s', (_name, change) => {
  const runtime = stable();
  change(runtime);
  expect(() => assertPhpRuntime(runtime)).toThrow('fresh private writable OPcache file cache');
});

test.each([
  ['OPcache absent', runtime => { delete runtime.opcache; }],
  ['extension disabled', runtime => { runtime.opcache.version = null; }],
  ['cache disabled', runtime => { runtime.opcache.enable = '0'; }],
  ['CLI cache disabled', runtime => { runtime.opcache.enable_cli = '0'; }],
  ['optimizer enabled', runtime => { runtime.opcache.optimization_level = '0x7FFEBFFF'; }],
  ['fresh source excluded from cache', runtime => { runtime.opcache.file_update_protection = '2'; }],
])('rejects an unstable compiler before collecting partitions: %s', (_name, change) => {
  const runtime = stable();
  change(runtime);
  expect(() => assertPhpRuntime(runtime)).toThrow('stable native graphs');
});

test('a failed external PHP cleanup keeps the primary collection failure visible', async () => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'php-cleanup-failure-'));
  const previous = process.env.COVERAGE_PHP;
  try {
    // Creates the cache like a real runtime, then fails the probe and the cleanup.
    const fake = path.join(directory, 'php');
    fs.writeFileSync(fake, [
      '#!/bin/sh',
      'for last; do :; done',
      'case "$*" in',
      '  *"Cannot create compiler cache"*) printf \'{"cache":"/tmp/%s","scanDirectory":"/tmp/%s-ini"}\' "$last" "$last" ;;',
      '  *"Unsafe compiler cache cleanup"*) echo "cleanup exploded" >&2; exit 1 ;;',
      '  *) echo "probe exploded" >&2; exit 1 ;;',
      'esac',
    ].join('\n'), { mode: 0o755 });
    process.env.COVERAGE_PHP = fake;
    const collection = main(['--root', ROOT, '--language', 'php', '--collect-only', '--output-dir', path.join(directory, 'out'), '--report-json', path.join(directory, 'report.json')]);
    await expect(collection).rejects.toThrow(/probe exploded[\s\S]*PHP runtime cleanup also failed:[\s\S]*cleanup exploded/);
    expect(fs.existsSync(path.join(directory, 'report.json'))).toBe(false);
  } finally {
    if (previous === undefined) delete process.env.COVERAGE_PHP;
    else process.env.COVERAGE_PHP = previous;
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test.each([
  ['wrong PHP', runtime => { runtime.php = '8.4.0'; }],
  ['driver absent', runtime => { runtime.xdebug = null; }],
  ['coverage mode disabled', runtime => { runtime.mode = ['develop']; }],
])('rejects an unsupported measurement runtime: %s', (_name, change) => {
  const runtime = stable();
  change(runtime);
  expect(() => assertPhpRuntime(runtime)).toThrow('PHP 7.4 with Xdebug');
});
