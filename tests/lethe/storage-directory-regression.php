<?php
// CLI-only filesystem regression; no application, database or network.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root=dirname(__DIR__,2);
$package=getenv('LETHE_PACKAGE_DIR') ?: (is_file($root.'/lib/Lethe/Storage.php') ? $root: $root.'/vendor/prochor666/lethe');
require $package.'/lib/Lethe/Storage.php';
use Lethe\Storage;
$fixture=str_replace('\\','/',sys_get_temp_dir()).'/lethe-directory-'.bin2hex(random_bytes(8));
$checks=0;
$links=[];
$cwd=getcwd();
function check($ok,$label) {
    global $checks;
    if (!$ok) { throw new RuntimeException($label); }
    ++$checks;
}
mkdir($fixture);
try {
    mkdir($fixture.'/empty');
    check(Storage::deleteDir($fixture.'/empty')===true,'empty directory');
    check(Storage::deleteDir($fixture.'/missing')===false,'missing directory');
    mkdir($fixture.'/tree/nested/deep',0755,true);
    file_put_contents($fixture.'/tree/a.txt','a');
    file_put_contents($fixture.'/tree/nested/deep/b.txt','b');
    check(Storage::deleteDir($fixture.'/tree')===true && !file_exists($fixture.'/tree'),'normal recursive deletion');
    mkdir($fixture.'/relative');
    file_put_contents($fixture.'/relative/a.txt','a');
    chdir($fixture);
    check(Storage::deleteDir('relative')===true,'relative path');
    chdir($cwd);
    mkdir($fixture.'/outside');
    file_put_contents($fixture.'/outside/keep.txt','outside');
    mkdir($fixture.'/protected');
    file_put_contents($fixture.'/protected/a-first.txt','untouched');
    $link=$fixture.'/protected/z-link';
    if (DIRECTORY_SEPARATOR==='\\') {
        exec('cmd /c mklink /J "'.str_replace('/','\\',$link).'" "'.str_replace('/','\\',$fixture.'/outside').'" 2>NUL',$output,$status);
        check($status===0,'create fixture junction');
    } else { check(symlink($fixture.'/outside',$link),'create fixture symlink'); }
    $links[]=$link;
    check(Storage::deleteDir($link)===false,'reject linked root');
    check(Storage::deleteDir($fixture.'/protected')===false,'reject nested link');
    check(is_file($fixture.'/protected/a-first.txt'),'preflight leaves earlier files intact');
    check(is_file($fixture.'/outside/keep.txt'),'outside file survives');
    mkdir($fixture.'/outside/child');
    file_put_contents($fixture.'/outside/child/keep.txt','outside child');
    check(Storage::deleteDir($link.'/child')===false,'reject linked ancestor');
    check(is_file($fixture.'/outside/child/keep.txt'),'linked ancestor preserves outside child');
    echo 'PASS: '.$checks." directory deletion checks\n";
} finally {
    chdir($cwd);
    foreach ($links as $link) {
        if (DIRECTORY_SEPARATOR==='\\') { rmdir($link); } else { unlink($link); }
    }
    if (!Storage::deleteDir($fixture)) { throw new RuntimeException('Fixture cleanup failed: '.$fixture); }
}
