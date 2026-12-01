const fs = require('fs');
const path = require('path');
const os = require('os');
const { DockerPhp } = require('../../../../scripts/coverage/docker-php');
const { run } = require('../../../../scripts/coverage/process');
const { assertPhpRuntime, PHP_RUNTIME_PROBE } = require('../../../../scripts/coverage/run');

const ROOT = path.resolve(__dirname, '../../../..');
// Historical PHP7.4 compiler controls are separate from canonical PHP8.4 coverage.
const legacyImage = process.env.COVERAGE_PHP_LEGACY_DOCKER_IMAGE;
const dockerTest = legacyImage ? test : test.skip;

dockerTest('fresh real Order declarations retain identical native graphs in both load orders', async () => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'php-compiler-'));
  const root = path.join(directory, 'source');
  const output = path.join(directory, 'output');
  const invoke = async (command, args, cwd, env = {}) => (await run(command, args, { cwd, env, timeout: 30000 })).stdout.trim();
  const runtime = new DockerPhp(legacyImage, root, output, invoke);
  const program = path.join(output, 'compiler-proof.php');
  const shapes = path.join(ROOT, 'scripts/coverage/php-shapes.php');
  const observations = {};
  try {
    for (const file of ['src/Hooks/Order.php', 'src/Order/OrderMetadata.php', 'src/Exceptions/OrderStatusLockException.php']) {
      fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true });
      fs.copyFileSync(path.join(ROOT, file), path.join(root, file));
    }
    fs.symlinkSync(path.join(ROOT, 'vendor'), path.join(root, 'vendor'), 'dir');
    fs.mkdirSync(output, { recursive: true });
    fs.writeFileSync(program, String.raw`<?php
require $argv[1] . '/vendor/autoload.php';
require $argv[2];
define('ABSPATH', __DIR__ . '/');
require $argv[1] . '/src/Order/OrderMetadata.php';
$source = $argv[1] . '/src/Hooks/Order.php';
$fresh = __DIR__ . '/fresh-Order.php';
copy($source, $fresh);
$filter = new SebastianBergmann\CodeCoverage\Filter;
$filter->includeFile($fresh);
$coverage = new SebastianBergmann\CodeCoverage\CodeCoverage((new SebastianBergmann\CodeCoverage\Driver\Selector)->forLineAndPathCoverage($filter), $filter);
$coverage->start('compile:' . $argv[3]);
// Refresh immediately before compilation: the default two-second protection must exclude it.
copy($source, $fresh);
clearstatcache(true, $fresh);
$exception = $argv[1] . '/src/Exceptions/OrderStatusLockException.php';
foreach ($argv[3] === 'consumer-first' ? [$fresh, $exception] : [$exception, $fresh] as $file) require $file;
$coverage->stop();
echo json_encode(['cached' => opcache_is_script_cached($fresh), 'shapes' => coverageGraphShapes($coverage)], JSON_THROW_ON_ERROR);
`);
    await runtime.start();
    await runtime.stage([program, shapes]);
    const compilers = {
      historical: ['-d', 'opcache.enable_cli=0'],
      protectedFreshFile: ['-d', 'opcache.file_update_protection=2'],
      stable: [],
    };
    for (const [compiler, flags] of Object.entries(compilers)) {
      observations[compiler] = {};
      for (const order of ['consumer-first', 'dependency-first']) {
        observations[compiler][order] = JSON.parse(await runtime.execute(['-d', 'auto_prepend_file=', ...flags, program, root, shapes, order], {}));
      }
    }
    const method = `${path.join(output, 'fresh-Order.php')}|MercadoPago\\Woocommerce\\Hooks\\Order->syncPendingStatusOrders`;
    for (const compiler of ['historical', 'protectedFreshFile']) {
      expect(observations[compiler]['consumer-first'].cached).toBe(false);
      expect(observations[compiler]['consumer-first'].shapes[method]).toBeDefined();
      expect(observations[compiler]['consumer-first'].shapes[method]).not.toEqual(observations[compiler]['dependency-first'].shapes[method]);
    }
    expect(observations.stable['consumer-first'].cached).toBe(true);
    expect(observations.stable['dependency-first'].cached).toBe(true);
    expect(Object.keys(observations.stable['consumer-first'].shapes).length).toBeGreaterThan(30);
    expect(observations.stable['consumer-first'].shapes).toEqual(observations.stable['dependency-first'].shapes);
    const sync = observations.stable['consumer-first'].shapes[method];
    expect(Object.keys(sync.branches)).toHaveLength(16);
    expect(sync.paths).toHaveLength(14);
  } finally {
    if (process.env.COVERAGE_TEST_ARTIFACT_DIR) {
      fs.mkdirSync(process.env.COVERAGE_TEST_ARTIFACT_DIR, { recursive: true });
      fs.writeFileSync(path.join(process.env.COVERAGE_TEST_ARTIFACT_DIR, 'php-compiler-observations.json'), JSON.stringify(observations, null, 2));
    }
    await runtime.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
}, 120000);

dockerTest('a fresh private bytecode cache keeps real static-call graphs stable across PHPUnit processes', async () => {
  for (const first of ['consumer-first', 'dependency-first']) {
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'php-worker-compiler-'));
    const root = path.join(directory, 'source');
    const output = path.join(directory, 'output');
    const invoke = async (command, args, cwd, env = {}) => (await run(command, args, { cwd, env, timeout: 30000 })).stdout.trim();
    const runtime = new DockerPhp(legacyImage, root, output, invoke);
    const program = path.join(output, 'worker-compiler-proof.php');
    const shapes = path.join(ROOT, 'scripts/coverage/php-shapes.php');
    try {
      for (const file of [
        'src/SmartPix/Contracts/SmartPixMetricSink.php',
        'src/SmartPix/Adapters/Telemetry/SmartPixEnvironment.php',
        'src/SmartPix/Adapters/Telemetry/SmartPixCoreMonitorMetricSink.php',
      ]) {
        fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true });
        fs.copyFileSync(path.join(ROOT, file), path.join(root, file));
      }
      fs.symlinkSync(path.join(ROOT, 'vendor'), path.join(root, 'vendor'), 'dir');
      fs.mkdirSync(output, { recursive: true });
      fs.writeFileSync(program, String.raw`<?php
require $argv[1] . '/vendor/autoload.php';
require $argv[2];
define('ABSPATH', __DIR__ . '/');
define('MP_VERSION', '8.10.3');
require $argv[1] . '/src/SmartPix/Contracts/SmartPixMetricSink.php';
$dependency = $argv[1] . '/src/SmartPix/Adapters/Telemetry/SmartPixEnvironment.php';
if ($argv[3] === 'dependency-first') require $dependency;
$file = $argv[1] . '/src/SmartPix/Adapters/Telemetry/SmartPixCoreMonitorMetricSink.php';
$filter = new SebastianBergmann\CodeCoverage\Filter;
$filter->includeFile($file);
$coverage = new SebastianBergmann\CodeCoverage\CodeCoverage((new SebastianBergmann\CodeCoverage\Driver\Selector)->forLineAndPathCoverage($filter), $filter);
$coverage->start('worker-compile:' . $argv[3]);
require $file;
$coverage->stop();
echo json_encode(coverageGraphShapes($coverage), JSON_THROW_ON_ERROR);
`);
      await runtime.start();
      const initial = JSON.parse(await runtime.execute(['-r', PHP_RUNTIME_PROBE], {}));
      expect(() => assertPhpRuntime(initial)).not.toThrow();
      await runtime.stage([program, shapes]);
      const collect = async (order, flags = []) => JSON.parse(await runtime.execute([...flags, program, root, shapes, order], {}));
      const other = first === 'consumer-first' ? 'dependency-first' : 'consumer-first';
      const memoryOnly = ['-d', 'opcache.file_cache='];
      expect(await collect(first, memoryOnly)).not.toEqual(await collect(other, memoryOnly));
      const original = await collect(first);
      expect(Object.keys(original).some(key => key.endsWith('->fromPlugin'))).toBe(true);
      // Restaging tooling must not flush measured sources and reintroduce load-order differences.
      fs.appendFileSync(program, '\n// Updated diagnostic helper.\n');
      await runtime.stage([program]);
      expect(await collect(other)).toEqual(original);
      const reused = JSON.parse(await runtime.execute(['-r', PHP_RUNTIME_PROBE], {}));
      expect(reused.opcache.file_cache.foreign_entries).toBeGreaterThan(0);
      expect(() => assertPhpRuntime(reused)).toThrow('fresh private writable OPcache file cache');
    } finally {
      await runtime.close();
      fs.rmSync(directory, { recursive: true, force: true });
    }
  }
}, 180000);
