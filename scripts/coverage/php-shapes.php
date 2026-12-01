<?php
// Compare native identities before merging. No approximate matching or counter rewriting.
function coverageCanonicalGraph($value)
{
    if (!is_array($value)) {
        if (is_object($value) || is_resource($value) || (is_float($value) && !is_finite($value))) {
            throw new RuntimeException('Native coverage graph metadata must contain finite scalar values and arrays');
        }
        return $value;
    }
    if ($value && array_keys($value) !== range(0, count($value) - 1)) {
        ksort($value, SORT_STRING);
    }
    foreach ($value as &$item) {
        $item = coverageCanonicalGraph($item);
    }
    return $value;
}

function coverageGraphShapes($coverage): array
{
    return iterator_to_array(coverageEachGraphShape($coverage));
}

// Generator entrypoint retained for the native graph oracle.
function coverageGraphShapeEntries($coverage): Generator
{
    yield from coverageEachGraphShape($coverage);
}

function coverageEachGraphShape($coverage): Generator
{
    foreach ($coverage->getData(true)->functionCoverage() as $file => $functions) {
        foreach ($functions as $name => $function) {
            // File/Builder counts named functions and methods, not Xdebug's file
            // context. Keep that raw context and all line hits in the native merge.
            if ($name === '{main}') {
                continue;
            }
            foreach ($function['branches'] as &$branch) {
                unset($branch['hit'], $branch['out_hit']);
            }
            unset($branch);
            foreach ($function['paths'] as &$path) {
                unset($path['hit']);
            }
            unset($path);
            yield $file . '|' . $name => coverageCanonicalGraph($function);
        }
    }
}

function coverageAssertCompatible(array &$known, $coverage, string $input): void
{
    foreach (coverageEachGraphShape($coverage) as $key => $shape) {
        // Keep the complete typed metadata, without retaining another PHP array
        // tree for every native path. No hashes, ID mapping or approximate match.
        $encoded = serialize($shape);
        // Associative-key order does not change a graph. Node/path identities and
        // ordered edge/path sequences must match exactly, including opcode bounds.
        if (isset($known[$key]) && $known[$key] !== $encoded) {
            [$file, $function] = explode('|', $key, 2);
            $source = strrpos($file, '/src/');
            $display = ($source === false ? basename($file) : substr($file, $source + 1)) . '|' . $function;
            throw new RuntimeException('PHP coverage graph mismatch before native merge: ' . $display . ' in ' . basename($input) . '. Inspect the retained native graphs and declaration receipts for compilation-context differences; do not normalize IDs or extend the preload recipe automatically.');
        }
        $known[$key] = $encoded;
    }
}
