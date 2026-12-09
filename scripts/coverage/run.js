#!/usr/bin/env node
'use strict';

const fs = require('fs');
const path = require('path');
const os = require('os');
const { spawnSync } = require('child_process');
const { run: runProcess, cancel } = require('./process');
const { randomUUID } = require('crypto');
const { DockerPhp } = require('./docker-php');
const { phpProfile } = require('./php-profile');
const { validatePolicy } = require('./policy');
let dockerPhp;
let externalPhp;
const { metric, relativeSource, normalizeJs, modulesFor, enforce, validateFiles, sourceInventory, validateInventory, hashFiles } = require('./report');
const HARNESS = path.resolve(__dirname, '../..');
let deadline;

function assertNodeRuntime(version = process.versions.node) {
  const match = /^22\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/.exec(version);
  if (!match || Number(match[1]) < 23 || (Number(match[1]) === 23 && Number(match[2]) < 4)) {
    throw new Error('Coverage requires Node 22.23.4 or newer in the 22.x line');
  }
}

const PHP_RUNTIME_PROBE = [
  '$cache=ini_get("opcache.file_cache");$preload=ini_get("auto_prepend_file");$foreign=0;',
  '$private=$cache && is_dir($cache) && !is_link($cache) && (fileperms($cache) & 0077)===0;',
  'if($private){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cache,FilesystemIterator::SKIP_DOTS)) as $entry){',
  'if($entry->isLink() || ($entry->isFile() && (!$preload || substr($entry->getPathname(),-strlen($preload.".bin"))!==$preload.".bin")))++$foreign;}}',
  // PHPUnit process isolation forwards only Xdebug/PCOV -d flags; children must inherit the cache from INI.
  '$children=false;if($private){$out=[];$code=1;exec("XDEBUG_MODE=off ".escapeshellarg(PHP_BINARY)." -d auto_prepend_file= -d opcache.enable_cli=0 -r ".escapeshellarg("echo ini_get(\'opcache.file_cache\');"),$out,$code);',
  '$children=$code===0 && implode("",$out)===$cache;}',
  'echo json_encode(["php"=>PHP_VERSION,"xdebug"=>phpversion("xdebug") ?: null,"mode"=>function_exists("xdebug_info") ? xdebug_info("mode") : [],',
  '"preload"=>$preload ? hash_file("sha256",$preload) : null,"opcache"=>["version"=>phpversion("Zend OPcache") ?: null,"enable"=>ini_get("opcache.enable"),',
  '"enable_cli"=>ini_get("opcache.enable_cli"),"optimization_level"=>ini_get("opcache.optimization_level"),"file_update_protection"=>ini_get("opcache.file_update_protection"),',
  '"file_cache"=>["configured"=>(bool)$cache,"private"=>(bool)$private,"writable"=>$private && is_writable($cache),"foreign_entries"=>$foreign,"children"=>$children,',
  '"only"=>(bool)ini_get("opcache.file_cache_only"),"consistency_checks"=>(bool)ini_get("opcache.file_cache_consistency_checks")]]],JSON_THROW_ON_ERROR);',
].join('');

function assertPhpRuntime(runtime) {
  if (!runtime.php || !runtime.php.startsWith('7.4.') || !runtime.xdebug || !Array.isArray(runtime.mode) || !runtime.mode.includes('coverage')) {
    throw new Error('Coverage requires PHP 7.4 with Xdebug branch/path support enabled');
  }
  assertPhpCompilerCache(runtime);
}

function assertPhpCompilerCache(runtime) {
  const compiler = runtime.opcache;
  if (!compiler || !compiler.version || compiler.enable !== '1' || compiler.enable_cli !== '1'
    || Number(compiler.optimization_level) !== 0 || Number(compiler.file_update_protection) !== 0) {
    throw new Error('Coverage requires OPcache CLI enabled with optimization_level=0 and file_update_protection=0 for stable native graphs');
  }
  const cache = compiler.file_cache;
  if (!cache || !cache.configured || !cache.private || !cache.writable || cache.foreign_entries !== 0
    || cache.children !== true || cache.only !== false || cache.consistency_checks !== true) {
    throw new Error('Coverage requires a fresh private writable OPcache file cache shared by PHPUnit workers and isolated child processes, with consistency checks enabled');
  }
}

// Canonical measurement and historical PHP7.4 controls have separate runtime contracts.
function assertCanonicalPhpRuntime(runtime) {
  if (!runtime.php || !runtime.php.startsWith('8.4.') || runtime.xdebug !== '3.5.0'
    || !Array.isArray(runtime.mode) || !runtime.mode.includes('coverage')) {
    throw new Error('Coverage requires PHP 8.4 with Xdebug 3.5.0 branch/path support. For quality:push, select WOO_QUALITY_COVERAGE_PHP_DOCKER_IMAGE or WOO_QUALITY_COVERAGE_PHP; for direct collection, use --php-docker-image or COVERAGE_PHP.');
  }
  assertPhpCompilerCache(runtime);
}

function comparablePhpRuntime(runtime) {
  // Per-collection cache paths stay in bootstrap receipts, not cross-snapshot identity.
  return { ...runtime, opcache: { ...runtime.opcache, directives: {
    ...runtime.opcache.directives, file_cache: '<private-collection-cache>',
  } } };
}

// Create and remove the cache in PHP's filesystem: COVERAGE_PHP may be a remote wrapper.
// A sibling scan directory carries the cache into PHPUnit's isolated children, which ignore -d flags.
const CREATE_PHP_CACHE = String.raw`
$base=realpath(sys_get_temp_dir());
$name=$argv[1];
if(!$base || !preg_match('/\Awoo-coverage-[0-9a-f-]{36}\z/D',$name))throw new RuntimeException("Invalid compiler cache name");
$cache=$base.DIRECTORY_SEPARATOR.$name;
$ini=$cache."-ini";
if(!mkdir($cache,0700))throw new RuntimeException("Cannot create compiler cache");
if(!mkdir($ini,0700) || file_put_contents($ini."/zz-woo-coverage-cache.ini","opcache.file_cache=\"".$cache."\"\n")===false){@rmdir($ini);rmdir($cache);throw new RuntimeException("Cannot create compiler cache configuration");}
$current=getenv("PHP_INI_SCAN_DIR");
$scan=$current!==false ? $current : PHP_CONFIG_FILE_SCAN_DIR;
echo json_encode(["cache"=>$cache,"scanDirectory"=>($scan==="" ? "" : $scan.PATH_SEPARATOR).$ini],JSON_THROW_ON_ERROR);
`;
const REMOVE_PHP_CACHE = String.raw`
$cache=$argv[1];$base=realpath(sys_get_temp_dir());
if(!$base || dirname($cache)!==$base || !preg_match('/\Awoo-coverage-[0-9a-f-]{36}\z/D',basename($cache)) || is_link($cache) || !is_dir($cache) || realpath($cache)!==$cache || (fileperms($cache)&0077)!==0)throw new RuntimeException("Unsafe compiler cache cleanup");
$ini=$cache."-ini";$config=$ini."/zz-woo-coverage-cache.ini";
if(is_link($ini) || !is_dir($ini) || realpath($ini)!==$ini || is_link($config) || !is_file($config) || count(scandir($ini))!==3)throw new RuntimeException("Unsafe compiler cache configuration cleanup");
if(!unlink($config) || !rmdir($ini))throw new RuntimeException("Cannot remove compiler cache configuration");
$entries=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cache,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
foreach($entries as $entry){
    if($entry->isLink() || !$entry->isDir())$removed=unlink($entry->getPathname());
    else $removed=rmdir($entry->getPathname());
    if(!$removed)throw new RuntimeException("Cannot remove compiler cache entry");
}
if(!rmdir($cache))throw new RuntimeException("Cannot remove compiler cache");
`;

class ExternalPhp {
  constructor(command, root, invoke) {
    this.command = command;
    this.root = root;
    this.invoke = invoke;
  }

  async start() {
    const created = JSON.parse(await this.invoke(this.command, ['-d', 'auto_prepend_file=', '-d', 'opcache.enable_cli=0', '-r', CREATE_PHP_CACHE, `woo-coverage-${randomUUID()}`], this.root, { XDEBUG_MODE: 'off' }));
    const cache = created && created.cache;
    if (typeof cache !== 'string' || !cache.startsWith('/') || !/^woo-coverage-[0-9a-f-]{36}$/.test(path.posix.basename(cache))) {
      throw new Error('Invalid PHP compiler cache path');
    }
    this.cache = cache;
    if (typeof created.scanDirectory !== 'string' || !(created.scanDirectory === `${cache}-ini` || created.scanDirectory.endsWith(`:${cache}-ini`))) {
      throw new Error('Invalid PHP compiler cache configuration path');
    }
    this.scanDirectory = created.scanDirectory;
  }

  execute(args, env, log) {
    return this.invoke(this.command, ['-d', `opcache.file_cache=${this.cache}`, ...args], this.root, { ...env, PHP_INI_SCAN_DIR: this.scanDirectory }, log);
  }

  async close() {
    if (!this.cache) return;
    await this.invoke(this.command, ['-d', 'auto_prepend_file=', '-d', 'opcache.enable_cli=0', '-r', REMOVE_PHP_CACHE, this.cache], this.root, { XDEBUG_MODE: 'off' }, undefined, true);
    this.cache = undefined;
    this.scanDirectory = undefined;
  }
}

function options(argv) {
  const result = { root: process.cwd(), language: 'all', variant: 'all', 'collect-only': false, 'timeout-ms': 1800000, 'php-batch-size': 50, 'php-profile': process.env.COVERAGE_PHP_PROFILE || 'woo' };
  for (let index = 0; index < argv.length; index++) {
    const name = argv[index].replace(/^--/, '');
    if (name === 'collect-only') result[name] = true;
    else if (['root', 'output-dir', 'report-json', 'language', 'variant', 'timeout-ms', 'php-docker-image', 'php-batch-size', 'php-profile', 'base-snapshot-manifest'].includes(name) && argv[index + 1]) result[name] = argv[++index];
    else throw new Error(`Unknown or missing coverage option: ${argv[index]}`);
  }
  if (!['js', 'php', 'all'].includes(result.language) || !['v2', 'v2.1', 'all'].includes(result.variant)) throw new Error('Invalid coverage language/variant');
  result['timeout-ms'] = Number(result['timeout-ms']);
  if (!Number.isInteger(result['timeout-ms']) || result['timeout-ms'] < 1) throw new Error('Invalid coverage timeout');
  result['php-batch-size'] = Number(result['php-batch-size']);
  if (!Number.isInteger(result['php-batch-size']) || result['php-batch-size'] < 1 || result['php-batch-size'] > 50) throw new Error('Invalid PHP batch size');
  result.root = fs.realpathSync(result.root);
  result['output-dir'] = path.resolve(result['output-dir'] || path.join(result.root, 'coverage', 'measurement'));
  result['report-json'] = path.resolve(result['report-json'] || path.join(result['output-dir'], 'report.json'));
  return result;
}

async function run(command, args, root, env = {}, log, cleanup = false) {
  if (command === '__docker_php__') return dockerPhp.execute(args, env, log);
  if (command === '__external_php__') return externalPhp.execute(args, env, log);
  const invocation = `woo-coverage-${randomUUID()}`;
  try {
    const result = await runProcess(command, args, { cwd: root, env: { ...env, COVERAGE_INVOCATION_ID: invocation }, timeout: cleanup ? 10000 : Math.max(1, deadline - Date.now()) });
    if (log) fs.writeFileSync(log, result.stdout + result.stderr);
    return result.stdout.trim();
  } catch (error) {
    if (log) fs.writeFileSync(log, (error.stdout || '') + (error.stderr || '') + error.message);
    if (command === process.env.COVERAGE_PHP && process.env.COVERAGE_PHP_CLEANUP && ['TIMEOUT', 'CANCELLED'].includes(error.failure)) {
      await runProcess(process.env.COVERAGE_PHP_CLEANUP, [invocation], { cwd: root, timeout: 10000 });
    }
    if (error.failure === 'TIMEOUT') throw new Error(`Coverage deadline exceeded: ${command}; see ${log || 'runtime probe'}`);
    throw error;
  }
}

function git(root, args) {
  const result = spawnSync('git', ['--no-optional-locks', '-C', root, ...args], { encoding: 'utf8' });
  return result.status === 0 ? result.stdout.trim() : null;
}

function cleanArtifacts(directory) {
  fs.mkdirSync(directory, { recursive: true });
  fs.rmSync(path.join(directory, 'vm-metadata'), { recursive: true, force: true });
  fs.rmSync(path.join(directory, 'bootstrap-receipts'), { recursive: true, force: true });
  fs.rmSync(path.join(directory, 'compilation-receipts'), { recursive: true, force: true });
  const names = ['coverage-final.json', 'coverage-summary.json', 'run.log', 'raw.json', 'tests.xml', 'executed-tests.json', 'partitions.json', 'clover.xml', 'jest.config.cjs', 'phpunit.xml', 'test-results.json', 'bootstrap-context.json', 'bootstrap.php', 'bootstrap-declarations.php', 'bootstrap.log', 'php-bootstrap-summary.json', 'receipt-retention-failure.json'];
  for (const filename of fs.readdirSync(directory)) {
    if (names.includes(filename) || /^partition-\d+\.(php|log|xml)$/.test(filename)) fs.rmSync(path.join(directory, filename), { force: true });
  }
}

async function collectJs(opts, variant, policy) {
  const directory = path.join(opts['output-dir'], 'js', variant);
  cleanArtifacts(directory);
  const config = path.join(directory, 'jest.config.cjs');
  // Use the approved harness on both snapshots. Only each snapshot's sources/tests differ.
  fs.writeFileSync(config, `const base = require(${JSON.stringify(path.join(HARNESS, 'jest.config.js'))});\nmodule.exports = { ...base, rootDir: ${JSON.stringify(opts.root)}, coverageDirectory: ${JSON.stringify(directory)}, setupFilesAfterEnv: [${JSON.stringify(path.join(HARNESS, 'jest.setup.js'))}, ${JSON.stringify(path.join(HARNESS, 'scripts/coverage/jest-vm-metadata.js'))}], globalSetup: ${JSON.stringify(path.join(HARNESS, 'scripts/coverage/jest-global-setup.js'))}, coverageReporters: ['json','json-summary'], ${opts['collect-only'] ? 'coverageThreshold: undefined,' : ''} };\n`);
  try {
    await run(process.execPath, ['--no-compilation-cache', path.join(opts.root, 'node_modules/jest/bin/jest.js'), '--config', config, '--runInBand', '--coverage', '--json', '--outputFile', path.join(directory, 'test-results.json')], opts.root,
      { SUPER_TOKEN_VERSION: variant, COVERAGE_VM_RECEIPT_DIR: path.join(directory, 'vm-metadata') }, path.join(directory, 'run.log'));
  } catch (error) {
    for (const filename of ['coverage-final.json', 'coverage-summary.json']) fs.rmSync(path.join(directory, filename), { force: true });
    throw error;
  }
  const testResults = JSON.parse(fs.readFileSync(path.join(directory, 'test-results.json'), 'utf8'));
  if (!testResults.success || !testResults.numTotalTests) throw new Error('Jest did not execute a successful non-empty suite');
  const artifact = path.join(directory, 'coverage-final.json');
  const files = normalizeJs(JSON.parse(fs.readFileSync(artifact, 'utf8')), opts.root);
  validateFiles(files);
  validateInventory(files, sourceInventory(opts.root, 'js', policy.js));
  const result = { language: 'js', variant, provider: 'v8', files, modules: modulesFor(files, policy.js), artifacts: { coverage: artifact, tests: path.join(directory, 'test-results.json'), vmMetadata: path.join(directory, 'vm-metadata'), log: path.join(directory, 'run.log') } };
  if (!opts['collect-only']) enforce(result, policy.js, policy);
  return result;
}

// PHPUnit applies phpunit.xml <ini> values at runtime, after the -d flag, so the plain suite limit
// (512M) used to replace the collector limit. With path coverage, the parent of process-isolated tests
// unserializes large child results and ran out of memory. Only the generated config changes.
const PHP_COVERAGE_MEMORY_LIMIT = '2G';
// Export retains the complete native union. The 107-partition profile peaks at
// about 3.6 GiB even after streaming exact graph validation; workers stay at 2G.
const PHP_COVERAGE_EXPORT_MEMORY_LIMIT = '4G';

function phpunitCoverageConfig(xml, { root, bootstrap, directory, inventory }) {
  const escape = (value) => value.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  const escapedRoot = escape(root);
  // The canonical policy owns measured sources; the traditional XML may cover more modules.
  // Explicit files retain untested sources without narrowing the complete PHPUnit test suite.
  // Preserve the legacy pure-helper call used by baseline tests; collectPhp always supplies policy files.
  const include = inventory === undefined ? null : '<include>\n' + inventory.map(file => `            <file>${escape(path.join(root, file))}</file>`).join('\n') + '\n        </include>';
  return xml.replace('bootstrap="tests/bootstrap.php"', `bootstrap="${escape(bootstrap)}"`)
    .replace(/<include>[\s\S]*?<\/include>/, original => include === null ? original : include)
    .replace(/>src\//g, `>${escapedRoot}/src/`).replace('>tests</directory>', `>${escapedRoot}/tests</directory>`)
    .replace('cacheDirectory=".phpunit.cache/code-coverage"', `cacheDirectory="${directory}/cache"`)
    .replace(/<ini name="memory_limit" value="[^"]*"\s*\/>/, `<ini name="memory_limit" value="${PHP_COVERAGE_MEMORY_LIMIT}"/>`);
}

function normalizePhpCoverage(root, exported, groups, baseEntries) {
  const files = JSON.parse(fs.readFileSync(exported, 'utf8')).map(file => ({
    path: relativeSource(root, file.path), lines: file.lines,
    metrics: Object.fromEntries(Object.entries(file.counts).map(([key, counts]) => [key, metric(...counts)])),
  })).sort((a, b) => a.path.localeCompare(b.path));
  validateFiles(files);
  validateInventory(files, sourceInventory(root, 'php', groups, baseEntries));
  return files;
}

async function collectPhp(opts, policy, php, compilation) {
  const directory = path.join(opts['output-dir'], 'php');
  cleanArtifacts(directory);
  const recipePath = path.join(HARNESS, 'scripts/coverage/php-bootstrap.json');
  const recipe = JSON.parse(fs.readFileSync(recipePath));
  const baseEntries = opts['base-snapshot-manifest'] === undefined ? undefined
    : JSON.parse(fs.readFileSync(opts['base-snapshot-manifest'], 'utf8'));
  const sources = sourceInventory(opts.root, 'php', policy.php, baseEntries);
  const selected = phpProfile(opts.root, opts['php-profile'], recipe, sources);
  const compilationInvocations = { ...(selected.profile === 'woo' ? { declaration: randomUUID() } : {}), inventory: randomUUID() };
  const context = { ...selected, compilation, compilationInvocations, root: opts.root, directory, recipe, recipeSha256: require('crypto').createHash('sha256').update(fs.readFileSync(recipePath)).digest('hex') };
  const contextPath = path.join(directory, 'bootstrap-context.json');
  const guardHelper = path.join(opts.root, 'tests/Mocks/ExceptionGuardRuntime.php');
  const guardTest = path.join(opts.root, 'tests/Exceptions/DirectAccessGuardTest.php');
  if (fs.existsSync(guardHelper) || fs.existsSync(guardTest)) {
    if (!fs.existsSync(guardHelper) || !fs.existsSync(guardTest)) throw new Error('PHP coverage guard testcase/helper pair is incomplete.');
    const identity = filename => ({ path: filename, sha256: require('crypto').createHash('sha256').update(fs.readFileSync(filename)).digest('hex') });
    context.guardDelegation = { runId: randomUUID(), contextPath, deadlineUnixMs: deadline, testClass: 'MercadoPago\\Woocommerce\\Tests\\Exceptions\\DirectAccessGuardTest', helper: identity(guardHelper), test: identity(guardTest) };
  }
  fs.writeFileSync(contextPath, JSON.stringify(context));
  const helper = path.join(HARNESS, 'scripts/coverage/php-bootstrap.php');
  const guardAdapter = path.join(HARNESS, 'scripts/coverage/php-guard-delegation.php');
  const guardChild = path.join(HARNESS, 'scripts/coverage/php-guard-child.php');
  const wrapper = path.join(directory, 'bootstrap.php');
  const phpString = value => "'" + value.replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
  const readContext = `json_decode(file_get_contents(${phpString(contextPath)}), true, 512, JSON_THROW_ON_ERROR)`;
  fs.writeFileSync(wrapper, `<?php require_once ${phpString(helper)}; coverageCompilationRegister(${readContext}, 'phpunit'); ${context.guardDelegation ? `require_once ${phpString(guardAdapter)}; coverageGuardContext(${readContext});` : ''} ${selected.profile === 'woo' ? `coverageBootstrapLoad(${readContext}, false);` : `require ${phpString(path.join(opts.root, 'tests/bootstrap.php'))};`}\n`);
  if (dockerPhp) await dockerPhp.stage([helper, recipePath, path.join(HARNESS, 'scripts/coverage/php-shapes.php'), path.join(HARNESS, 'scripts/coverage/php-compilation-context.php'), ...(context.guardDelegation ? [guardAdapter, guardChild] : []), contextPath, wrapper]);
  let collectionFailure;
  let retentionFailure;
  const retainedReceipts = new Set();
  const retainReceipts = async () => {
    if (dockerPhp) {
      const receipts = ['compilation-receipts', ...(selected.profile === 'woo' ? ['bootstrap-receipts'] : [])];
      const retention = [];
      for (const name of receipts) {
        if (retainedReceipts.has(name)) {
          retention.push({ directory: name, retained: true });
          continue;
        }
        try {
          await dockerPhp.retrieve(path.join(directory, name));
          retainedReceipts.add(name);
          retention.push({ directory: name, retained: true });
        } catch (error) {
          retention.push({ directory: name, retained: false, error: error.message });
        }
      }
      if (retention.some(item => !item.retained)) {
        const diagnostic = path.join(directory, 'receipt-retention-failure.json');
        try {
          fs.writeFileSync(diagnostic, JSON.stringify({ schemaVersion: 1, canonicalAcceptance: false, collectionFailed: Boolean(collectionFailure), retention }, null, 2));
        } catch (error) {
          process.stderr.write(`PHP receipt retention diagnostic could not be written: ${error.message}\n`);
        }
        if (!retentionFailure) retentionFailure = new Error(`PHP receipt retention failed; see ${diagnostic}`);
        if (collectionFailure) process.stderr.write(`PHP receipt retention incomplete after collection failure; see ${diagnostic}\n`);
      }
    }
  };
  try {
    if (selected.profile === 'woo') {
      await run(php, ['-d', 'memory_limit=768M', helper, '--capture', contextPath], opts.root, { XDEBUG_MODE: 'coverage', COVERAGE_SOURCE_ROOT: opts.root, PHPUNIT_TEST: 'true', COVERAGE_COMPILATION_INVOCATION: compilationInvocations.declaration }, path.join(directory, 'bootstrap.log'));
      if (dockerPhp) await dockerPhp.retrieve(path.join(directory, 'bootstrap-declarations.php'));
    }
    const config = path.join(directory, 'phpunit.xml');
    const bootstrap = wrapper;
    fs.writeFileSync(config, phpunitCoverageConfig(fs.readFileSync(path.join(HARNESS, 'phpunit.xml'), 'utf8'), { root: opts.root, bootstrap, directory, inventory: sources }));
    const exported = path.join(directory, 'raw.json');
    const inventory = path.join(directory, 'tests.xml');
    await run(php, [path.join(opts.root, 'vendor/bin/phpunit'), '--configuration', config, '--list-tests-xml', inventory], opts.root, { XDEBUG_MODE: 'coverage', COVERAGE_SOURCE_ROOT: opts.root, COVERAGE_COMPILATION_INVOCATION: compilationInvocations.inventory });
    const testIds = JSON.parse(await run(php, [path.join(HARNESS, 'scripts/coverage/php-report.php'), opts.root, '--inventory', inventory], opts.root, { XDEBUG_MODE: 'coverage', COVERAGE_SOURCE_ROOT: opts.root }));
    if (!testIds.length) throw new Error('PHPUnit suite contains no partitions');
    const partitions = [];
    for (let index = 0; index < testIds.length; index += opts['php-batch-size']) partitions.push(testIds.slice(index, index + opts['php-batch-size']));
    for (const index of partitions.keys()) compilationInvocations[`partition-${index}`] = randomUUID();
    fs.writeFileSync(contextPath, JSON.stringify(context));
    if (dockerPhp) await dockerPhp.stage([contextPath]);
    const artifacts = selected.profile === 'woo' ? [path.join(directory, 'bootstrap-declarations.php')] : [];
    const junitFiles = [];
    for (const [index, testIds] of partitions.entries()) {
      const raw = path.join(directory, `partition-${index}.php`);
      const filter = '/^(?:' + testIds.map(id => id.replace(/[\\^$.*+?()[\]{}|/]/g, '\\$&')).join('|') + ')$/';
      const junit = path.join(directory, `partition-${index}.xml`);
      await run(php, ['-d', `memory_limit=${PHP_COVERAGE_MEMORY_LIMIT}`, path.join(opts.root, 'vendor/bin/phpunit'), '--configuration', config, '--filter', filter, '--fail-on-incomplete', '--fail-on-risky', '--path-coverage', '--coverage-php', raw, '--log-junit', junit], opts.root, { XDEBUG_MODE: 'coverage', COVERAGE_SOURCE_ROOT: opts.root, COVERAGE_COMPILATION_INVOCATION: compilationInvocations[`partition-${index}`] }, path.join(directory, `partition-${index}.log`));
      artifacts.push(raw);
      junitFiles.push(junit);
    }
    fs.writeFileSync(path.join(directory, 'partitions.json'), JSON.stringify(partitions, null, 2));
    // Preserve receipts before export, but still capture its primary error if retention also fails.
    // Any retention failure remains blocking in finally, even if a later copy succeeds.
    await retainReceipts();
    // Data-only native export must not compile measured sources or duplicate Xdebug state.
    await run(php, ['-d', 'auto_prepend_file=', '-d', 'opcache.enable_cli=0', '-d', `memory_limit=${PHP_COVERAGE_EXPORT_MEMORY_LIMIT}`, path.join(HARNESS, 'scripts/coverage/php-report.php'), opts.root, artifacts[0], exported, ...artifacts.slice(1)], opts.root, { XDEBUG_MODE: 'off', COVERAGE_TEST_INVENTORY: inventory, COVERAGE_JUNIT_FILES: JSON.stringify(junitFiles), COVERAGE_BOOTSTRAP_CONTEXT: contextPath });
    const files = normalizePhpCoverage(opts.root, exported, policy.php, baseEntries);
    const phpBootstrap = JSON.parse(fs.readFileSync(path.join(directory, 'php-bootstrap-summary.json')));
    const result = { language: 'php', variant: null, provider: 'xdebug-path-coverage', phpBootstrap, files, modules: modulesFor(files, policy.php), artifacts: { clover: path.join(directory, 'clover.xml'), raw: artifacts, partitions: path.join(directory, 'partitions.json'), tests: path.join(directory, 'executed-tests.json'), bootstrap: path.join(directory, 'php-bootstrap-summary.json') } };
    if (!opts['collect-only']) enforce(result, policy.php, policy);
    return result;
  } catch (error) {
    collectionFailure = error;
    throw error;
  } finally {
    await retainReceipts();
    if (!collectionFailure && retentionFailure) throw retentionFailure;
  }
}

async function main(argv) {
  require('./jest-global-setup').clearGitLocation(process.env);
  const opts = options(argv);
  deadline = Date.now() + opts['timeout-ms'];
  // Remove a previous success before any runtime/test validation. Never leave a stale green report.
  fs.rmSync(opts['report-json'], { force: true });
  assertNodeRuntime();
  fs.mkdirSync(opts['output-dir'], { recursive: true });
  const policy = validatePolicy(JSON.parse(fs.readFileSync(path.join(HARNESS, 'coverage-policy.json'))));
  const initialFingerprints = {
    measurement: hashFiles(HARNESS, ['scripts/coverage/run.js', 'scripts/coverage/report.js', 'scripts/coverage/policy.js', 'scripts/coverage/php-report.php', 'scripts/coverage/process.js', 'scripts/coverage/docker-php.js', 'scripts/coverage/php-filter.php', 'scripts/coverage/jest-vm-metadata.js', 'scripts/coverage/php-bootstrap.php', 'scripts/coverage/php-bootstrap.json', 'scripts/coverage/php-profile.js', 'scripts/coverage/php-shapes.php', 'scripts/coverage/php-compilation-context.php', 'scripts/coverage/php-guard-delegation.php', 'scripts/coverage/php-guard-child.php']),
    configuration: hashFiles(HARNESS, ['scripts/coverage/policy.js', 'jest.config.js', 'jest.setup.js', 'scripts/coverage/jest-global-setup.js', 'scripts/coverage/jest-vm-metadata.js', 'phpunit.xml', 'scripts/coverage/php-bootstrap.json', 'scripts/coverage/php-bootstrap.php', 'scripts/coverage/php-profile.js', 'scripts/coverage/php-compilation-context.php', 'scripts/coverage/php-guard-delegation.php', 'scripts/coverage/php-guard-child.php']),
    dependencies: hashFiles(opts.root, ['package-lock.json', 'composer.lock']),
  };
  const runtimes = { node: process.versions.node };
  if (opts.language !== 'php') runtimes.jest = require(path.join(opts.root, 'node_modules/jest/package.json')).version;
  const results = [];
  if (opts.language !== 'php') {
    for (const variant of opts.variant === 'all' ? ['v2', 'v2.1'] : [opts.variant]) results.push(await collectJs(opts, variant, policy));
  }
  if (opts.language !== 'js') {
    let failure;
    try {
      if (opts['php-docker-image']) {
        dockerPhp = new DockerPhp(opts['php-docker-image'], opts.root, opts['output-dir'], run);
        await dockerPhp.start();
      }
      if (!dockerPhp) {
        externalPhp = new ExternalPhp(process.env.COVERAGE_PHP || 'php', opts.root, run);
        await externalPhp.start();
      }
      const php = dockerPhp ? '__docker_php__' : '__external_php__';
      const runtime = JSON.parse(await run(php, ['-r', PHP_RUNTIME_PROBE], opts.root, { XDEBUG_MODE: 'coverage' }));
      assertCanonicalPhpRuntime(runtime);
      const compilationHelper = path.join(HARNESS, 'scripts/coverage/php-compilation-context.php');
      if (dockerPhp) await dockerPhp.stage([compilationHelper]);
      const compilation = JSON.parse(await run(php, ['-r', 'require $argv[1]; echo json_encode(coverageCompilationContext(), JSON_THROW_ON_ERROR);', compilationHelper], opts.root, { XDEBUG_MODE: 'coverage', COVERAGE_SOURCE_ROOT: opts.root }));
      Object.assign(runtimes, comparablePhpRuntime(compilation));
      runtimes.phpCompilerCache = runtime.opcache.file_cache;
      if (dockerPhp) runtimes.phpImage = dockerPhp.imageId;
      runtimes.phpBatchSize = opts['php-batch-size'];
      runtimes.phpProfile = opts['php-profile'];
      runtimes.phpunit = await run(php, [path.join(opts.root, 'vendor/bin/phpunit'), '--version'], opts.root);
      runtimes.phpExport = { memoryLimit: PHP_COVERAGE_EXPORT_MEMORY_LIMIT, xdebugMode: 'off', opcacheCli: false };
      fs.writeFileSync(path.join(opts['output-dir'], 'php-runtime-probe.json'), JSON.stringify({ coverageValidated: false, runtimes }, null, 2) + os.EOL);
      results.push(await collectPhp(opts, policy, php, compilation));
    } catch (error) {
      failure = error;
      throw error;
    } finally {
      try {
        if (externalPhp) await externalPhp.close();
        if (dockerPhp) await dockerPhp.close();
      } catch (cleanupError) {
        // A cleanup failure alone still blocks the report, but must not hide the primary failure.
        if (!failure) throw cleanupError;
        failure.message = `${failure.message}; PHP runtime cleanup also failed: ${cleanupError.message}`;
      } finally {
        externalPhp = undefined;
        dockerPhp = undefined;
      }
    }
  }
  const hashText = value => require('crypto').createHash('sha256').update(JSON.stringify(value)).digest('hex');
  const report = {
    schemaVersion: 1, valid: true, revision: { commit: git(opts.root, ['rev-parse', 'HEAD']), tree: git(opts.root, ['rev-parse', 'HEAD^{tree}']), dirty: Boolean(git(opts.root, ['status', '--porcelain'])) },
    fingerprints: {
      ...initialFingerprints, policy: hashText(policy), runtime: hashText(runtimes),
    }, runtimes, results,
  };
  fs.mkdirSync(path.dirname(opts['report-json']), { recursive: true });
  fs.writeFileSync(opts['report-json'], JSON.stringify(report, null, 2) + os.EOL);
  process.stdout.write(`Coverage report: ${opts['report-json']}\n`);
  return report;
}

if (require.main === module) {
  process.on('SIGTERM', cancel);
  process.on('SIGINT', cancel);
  main(process.argv.slice(2)).catch(error => { process.stderr.write(`${error.message}\n`); process.exitCode = 1; });
}
module.exports = { ExternalPhp, options, main, assertNodeRuntime, assertPhpRuntime, assertCanonicalPhpRuntime, comparablePhpRuntime, PHP_RUNTIME_PROBE, phpunitCoverageConfig, normalizePhpCoverage, PHP_COVERAGE_MEMORY_LIMIT };
