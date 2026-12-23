<?php $f=__DIR__.'/wp'.parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(is_dir($f)&&is_file("$f/index.php")&&$f!==__DIR__.'/wp/'){$_SERVER['SCRIPT_NAME']=$_SERVER['PHP_SELF']=rtrim(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH),'/').'/index.php';chdir($f);require "$f/index.php";return;}
if(is_file($f))return false; $_SERVER['SCRIPT_NAME']='/index.php'; chdir(__DIR__.'/wp'); require __DIR__.'/wp/index.php';
