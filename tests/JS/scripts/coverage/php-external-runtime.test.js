const os = require('os');
const { ExternalPhp } = require('../../../../scripts/coverage/run');
const { run } = require('../../../../scripts/coverage/process');
const phpTest = process.env.COVERAGE_PHP ? test : test.skip;
const invoke = async (command, args, cwd, env) => (await run(command, args, { cwd, env, timeout: 15000 })).stdout.trim();

phpTest('external PHP owns a fresh cache per collection, shares it across workers and removes it after failure', async () => {
  const caches = [];
  for (let collection = 0; collection < 2; collection++) {
    const runtime = new ExternalPhp(process.env.COVERAGE_PHP, os.tmpdir(), invoke);
    await runtime.start();
    const cache = runtime.cache;
    caches.push(cache);
    try {
      const first = JSON.parse(await runtime.execute(['-d', 'auto_prepend_file=', '-r', '$p=ini_get("opcache.file_cache");file_put_contents($p."/worker-proof","owned");echo json_encode([$p, fileperms($p)&0077]);'], { XDEBUG_MODE: 'off' }));
      expect(first).toEqual([cache, 0]);
      expect(await runtime.execute(['-d', 'auto_prepend_file=', '-r', 'echo file_get_contents(ini_get("opcache.file_cache")."/worker-proof");'], { XDEBUG_MODE: 'off' })).toBe('owned');
      // PHPUnit process isolation starts PHP_BINARY without the parent's -d flags.
      expect(await runtime.execute(['-d', 'auto_prepend_file=', '-r', 'exec(escapeshellarg(PHP_BINARY)." -d auto_prepend_file= -r ".escapeshellarg("echo ini_get(\'opcache.file_cache\');"),$out);echo implode("",$out);'], { XDEBUG_MODE: 'off' })).toBe(cache);
      await expect(runtime.execute(['-d', 'auto_prepend_file=', '-r', 'throw new RuntimeException("intentional worker failure");'], { XDEBUG_MODE: 'off' })).rejects.toThrow('intentional worker failure');
    } finally {
      await runtime.close();
    }
    expect(await invoke(process.env.COVERAGE_PHP, ['-d', 'auto_prepend_file=', '-r', 'echo is_dir($argv[1]) || is_dir($argv[1]."-ini") ? "present" : "removed";', cache], os.tmpdir(), { XDEBUG_MODE: 'off' })).toBe('removed');
  }
  expect(caches[0]).not.toBe(caches[1]);
});

phpTest('cleanup unlinks cache symlinks without following their targets', async () => {
  const runtime = new ExternalPhp(process.env.COVERAGE_PHP, os.tmpdir(), invoke);
  let target;
  try {
    await runtime.start();
    target = await runtime.execute(['-d', 'auto_prepend_file=', '-r', '$cache=ini_get("opcache.file_cache");$target=$cache."-target";mkdir($target,0700);file_put_contents($target."/keep.txt","keep");symlink($target,$cache."/outside");echo $target;'], { XDEBUG_MODE: 'off' });
    await runtime.close();
    expect(await invoke(process.env.COVERAGE_PHP, ['-d', 'auto_prepend_file=', '-r', 'echo file_get_contents($argv[1]."/keep.txt");', target], os.tmpdir(), { XDEBUG_MODE: 'off' })).toBe('keep');
  } finally {
    await runtime.close();
    if (target) await invoke(process.env.COVERAGE_PHP, ['-d', 'auto_prepend_file=', '-r', 'unlink($argv[1]."/keep.txt");rmdir($argv[1]);', target], os.tmpdir(), { XDEBUG_MODE: 'off' });
  }
});
