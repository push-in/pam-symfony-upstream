--TEST--
Test HttpKernelInterface with PAM_WORKER set outside of a PAM worker
--INI--
display_errors=1
--FILE--
<?php

$_SERVER['PAM_WORKER'] = '1';

require $_SERVER['SCRIPT_FILENAME'] = __DIR__.'/kernel.php';

?>
--EXPECTF--
OK Kernel (env=dev) foo_bar
