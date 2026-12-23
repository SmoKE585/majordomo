<?php

use MajorDoMo\Core\Api\Schema;
use MajorDoMo\Core\Migrations;
use MajorDoMo\Core\Migrations\Migration;

return new class extends Migration {
    public function version(): string { return '20261222_auth_passkeys'; }
    public function description(): string { return 'Ключи доступа WebAuthn'; }
    public function up(Migrations $migrations): void
    {
        foreach (Schema::passkeyStatements() as $statement) $migrations->database()->requireExec($statement);
    }
};
