<?php
/**
 * Which file names files.upload and media.upload refuse: code, however the name is written.
 * Run: docker compose exec -T wp php -d opcache.jit=0 -d memory_limit=1024M /aicom-tests/test-file-names.php
 */
if ( PHP_SAPI !== 'cli' ) { exit; } // never from the web
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/';
require_once '/var/www/html/wp-load.php';
$c = new ReflectionClass( 'AICOM_Module_Media' );
$o = $c->newInstanceWithoutConstructor();
$f = $c->getMethod( 'is_blocked_extension' );
$f->setAccessible( true );
$pass = $fail = 0;
$check = function ( string $name, bool $want ) use ( $o, $f, &$pass, &$fail ) {
    $ok = $f->invoke( $o, $name ) === $want;
    $ok ? $pass++ : $fail++;
    echo $ok ? '  [PASS] ' : '  [FAIL] ', $want ? 'refused ' : 'allowed ', json_encode( $name ), "\n";
};
foreach ( [ 'a.php', 'a.PHP', 'a.p?hp', 'a.php.', 'a.php ', 'a.php%', 'a.php.jpg', 'a.phtml', 'a.p[]html', 'a.php7', 'a.pht', 'a.phar', '.htaccess', '?.htaccess', '.user.ini', 'web.config', 'a.shtml' ] as $n ) { $check( $n, true ); }
foreach ( [ 'a.jpg', 'photo.2026.12.webp', 'my file.pdf', 'php guide.pdf', 'a.svg', 'a.html', 'data.csv', 'readme' ] as $n ) { $check( $n, false ); }

// The whole way: a key that may write to one folder.
$dir = wp_upload_dir()['basedir'] . '/aicom-t-names';
wp_mkdir_p( $dir );
$key = [ 'id' => 0, 'restrictions_json' => wp_json_encode( [ 'file_paths' => [ $dir ] ] ) ];
foreach ( [ 'x.p?hp' => 0, 'x.txt' => 1 ] as $n => $want ) {
    $o->handle_files_upload( [ 'path' => $dir, 'filename' => $n, 'base64_content' => base64_encode( 'x' ) ], $key, false );
    $n_files = count( glob( "$dir/*" ) );
    $n_files === $want ? $pass++ : $fail++;
    echo $n_files === $want ? '  [PASS] ' : '  [FAIL] ', json_encode( $n ), " leaves $want file(s)\n";
}
array_map( 'unlink', glob( "$dir/*" ) );
rmdir( $dir );
echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
