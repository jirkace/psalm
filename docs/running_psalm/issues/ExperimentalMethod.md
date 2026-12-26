# ExperimentalMethod

Emitted when a method marked `@experimental` is called or overridden, with [reportExperimentalUsage](https://psalm.dev/docs/running_psalm/configuration/#reportexperimentalusage) enabled

```php
<?php // reportExperimentalUsage="true"

final class Client {
    /** @experimental */
    public function stream(): void {}
}

(new Client())->stream(); // ExperimentalMethod
```
