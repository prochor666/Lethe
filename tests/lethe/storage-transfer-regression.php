<?php
namespace { if (PHP_SAPI!=='cli') { http_response_code(404); exit; } }
namespace Lethe {
    class Config { public static function query($key) { return false; } }
    class TransferFixture { public static $fail=false; }
    function stream_copy_to_stream($input,$output) {
        return TransferFixture::$fail ? false: \stream_copy_to_stream($input,$output);
    }
}
namespace {
    use Lethe\Storage;
    $root=dirname(__DIR__,2);
    $package=getenv('LETHE_PACKAGE_DIR') ?: (is_file($root.'/lib/Lethe/Storage.php') ? $root: $root.'/vendor/prochor666/lethe');
    require $package.'/lib/Lethe/Storage.php';
    $fixture=str_replace('\\','/',sys_get_temp_dir()).'/lethe-transfer-'.bin2hex(random_bytes(8));
    $links=[];$checks=0;
    function check($ok,$label) { global $checks;if (!$ok) { throw new \RuntimeException($label); }++$checks; }
    mkdir($fixture);
    try {
        mkdir($fixture.'/source/nested',0755,true);
        file_put_contents($fixture.'/source/a.txt','a');file_put_contents($fixture.'/source/nested/b.txt','b');
        check(Storage::copyFile($fixture.'/source/a.txt',$fixture.'/copy.txt')===true && file_get_contents($fixture.'/copy.txt')==='a','ordinary copy');
        check(Storage::copyFile($fixture.'/source/nested/b.txt',$fixture.'/copy.txt')===false && file_get_contents($fixture.'/copy.txt')==='a','copy refuses overwrite');
        check(Storage::copyDir($fixture.'/source',$fixture.'/copied')===true && is_file($fixture.'/copied/nested/b.txt'),'recursive copy');
        mkdir($fixture.'/merge/nested',0755,true);
        check(Storage::copyDir($fixture.'/source',$fixture.'/merge')===true,'merge into precreated empty directories for template installer');
        mkdir($fixture.'/collision/nested',0755,true);file_put_contents($fixture.'/collision/nested/b.txt','keep');
        check(Storage::copyDir($fixture.'/source',$fixture.'/collision')===false && !file_exists($fixture.'/collision/a.txt') && file_get_contents($fixture.'/collision/nested/b.txt')==='keep','batch collision preflight');
        check(Storage::copyDir($fixture.'/source',$fixture.'/source/child')===false && !file_exists($fixture.'/source/child'),'reject self-descendant copy');
        $cwd=getcwd();chdir($fixture);
        try {
            check(Storage::copyDir('source','./source/child')===false && !file_exists('source/child'),'reject aliased self-descendant copy');
            check(Storage::copyDir('source','relative-copy')===true && is_file('relative-copy/a.txt'),'relative copy destination');
        }
        finally { chdir($cwd); }
        check(Storage::copyDir($fixture.'/source',$fixture.'/new-parent/deep/copied')===true && is_file($fixture.'/new-parent/deep/copied/a.txt'),'nested missing destination parents');
        check(Storage::moveDir($fixture.'/source',$fixture.'/source/child')===false,'reject self-descendant move');
        check(Storage::moveDir($fixture.'/copied',$fixture.'/moved')===true && is_file($fixture.'/moved/nested/b.txt'),'ordinary move');
        check(Storage::moveDir($fixture.'/moved',$fixture.'/merge')===false && is_file($fixture.'/moved/a.txt'),'move refuses existing destination');
        \Lethe\TransferFixture::$fail=true;
        check(Storage::copyDir($fixture.'/source',$fixture.'/failed')===false,'copy propagates injected stream failure');
        \Lethe\TransferFixture::$fail=false;
        $link=$fixture.'/source/z-link';
        mkdir($fixture.'/outside');file_put_contents($fixture.'/outside/keep.txt','keep');
        if (DIRECTORY_SEPARATOR==='\\') {
            exec('cmd /c mklink /J "'.str_replace('/','\\',$link).'" "'.str_replace('/','\\',$fixture.'/outside').'" 2>NUL',$output,$status);check($status===0,'create fixture junction');
        } else { check(symlink($fixture.'/outside',$link),'create fixture symlink'); }
        $links[]=$link;
        check(Storage::copyDir($fixture.'/source',$fixture.'/rejected')===false && !file_exists($fixture.'/rejected'),'linked source tree rejected before writes');
        check(Storage::copyFile($link.'/keep.txt',$fixture.'/leak.txt')===false && !file_exists($fixture.'/leak.txt'),'linked source ancestor rejected');
        check(Storage::copyFile($fixture.'/copy.txt',$link.'/new.txt')===false && !file_exists($fixture.'/outside/new.txt'),'linked destination ancestor rejected');
        check(Storage::moveDir($fixture.'/source',$fixture.'/rejected-move')===false && is_file($fixture.'/source/a.txt'),'linked move rejected');
        echo 'PASS: '.$checks." transfer checks\n";
    } finally {
        foreach ($links as $link) { DIRECTORY_SEPARATOR==='\\' ? rmdir($link): unlink($link); }
        if (!Storage::deleteDir($fixture)) { throw new \RuntimeException('Fixture cleanup failed: '.$fixture); }
    }
}
