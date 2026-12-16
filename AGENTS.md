# Prepaid deployment checks

Before every commit or push, run `php artisan test tests/Feature/Deployment/AtomicDeploymentScriptTest.php` from the repository root. This checks all protected files, including shared files such as `routes/web.php` and `app/Providers/AppServiceProvider.php`. A marketing change can affect deployment.

If a protected file changed, review the diff for prepaid and payment compatibility and run the relevant feature tests. Follow [Local manifest maintenance](docs/deployment/zero-downtime-deployments.md#local-manifest-maintenance) to regenerate the manifest using its header version. Only include reviewed changes that belong to the same release. Keep unrelated working tree changes out of the manifest.

Review the staged manifest diff, rerun the test, and run `bash deploy.sh --check-prepaid-release .` before pushing a change to any protected file, the manifest, or the deployment driver. Use Git Bash on Windows. Verify that the checked sources match what will be pushed. Commit the manifest alongside the matching changes. Never bypass the guard or lower the contract version to clear a failure.
