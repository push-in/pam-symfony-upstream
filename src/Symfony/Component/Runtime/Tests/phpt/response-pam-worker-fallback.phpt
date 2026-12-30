--TEST--
Test Response with PAM_WORKER set outside of a PAM worker
--INI--
display_errors=1
--FILE--
<?php

$_SERVER['PAM_WORKER'] = '1';

require $_SERVER['SCRIPT_FILENAME'] = __DIR__.'/response.php';

?>
--EXPECTF--
OK Response foo_bar
