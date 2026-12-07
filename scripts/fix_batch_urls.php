<?php
$path = dirname(__DIR__) . '/data/logs/batch-playtest-latest.json';
$j = json_decode(file_get_contents($path), true);
$j['base_url'] = 'http://ufgium.loc';
foreach ($j['games'] as &$g) {
    $g['host_end_url'] = str_replace('http://127.0.0.1:8088', 'http://ufgium.loc', (string)$g['host_end_url']);
    foreach ($g['claim_urls'] as &$u) {
        $u['url'] = str_replace('http://127.0.0.1:8088', 'http://ufgium.loc', (string)$u['url']);
    }
}
unset($g, $u);
file_put_contents($path, json_encode($j, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
$md = "# Batch playtest — экраны окончания\n\n";
foreach ($j['games'] as $g) {
    $md .= "## {$g['tag']} · код `{$g['code']}` · стол {$g['table_size']}\n";
    $md .= "- Лог: `{$g['rel_md']}`\n";
    $md .= "- Экран хоста: {$g['host_end_url']}\n";
    foreach ($g['claim_urls'] as $u) {
        $md .= "  - {$u['name']}: {$u['url']}\n";
    }
    $md .= "\n";
}
file_put_contents(dirname(__DIR__) . '/data/logs/batch-playtest-latest.md', $md);
echo $md;
