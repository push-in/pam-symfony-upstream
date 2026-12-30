CHANGELOG
=========

8.3
---

 * Add `PamWorkerRunner`, used when the `PAM_WORKER` env var is truthy and `pam_handle_requests()` exists, to serve the application from PAM workers; it passes `worker_loop_max` to PAM only when the option or `FRANKENPHP_LOOP_MAX` is set
 * Boot the kernel in `FrankenPhpWorkerRunner` before waiting for each request

8.2
---

 * Shut the kernel down before cloning it when `FRANKENPHP_RESET_KERNEL` is set in `FrankenPhpWorkerRunner`
 * Collect garbage cycles in `FrankenPhpWorkerRunner` only when the root buffer of PHP is half full

8.1
---

 * Add `resolveType()` for customizing how types are resolved in runtimes extending `SymfonyRuntime`
 * Add support for apps returning a `Response` object in `FrankenPhpWorkerRunner`
 * Add `FRANKENPHP_RESET_KERNEL` to reset the kernel between requests

7.4
---

 * Add JSON encoded value support for `APP_RUNTIME_OPTIONS`
 * Add `FrankenPhpWorkerRunner`
 * Add automatic detection of FrankenPHP worker mode in `SymfonyRuntime`
 * Expose the runtime class in `$_SERVER['APP_RUNTIME']`
 * Expose the runtime options in `$_SERVER['APP_RUNTIME_OPTIONS']`
 * Make `project_dir` configurable in `composer.json`
 * Expose `project_dir` as `APP_PROJECT_DIR` env var

6.4
---

 * Add argument `bool $debug = false` to `HttpKernelRunner::__construct()`

5.4
---

 * The component is not experimental anymore
 * Add options "env_var_name" and "debug_var_name" to `GenericRuntime` and `SymfonyRuntime`
 * Add option "dotenv_overload" to `SymfonyRuntime`

5.3.0
-----

 * Add the component
