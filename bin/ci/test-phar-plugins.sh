#!/usr/bin/env bash

# Analyzes projects that use Decimal, PHPUnit, Laravel and Symfony with a built phar: Psalm and the bundled plugins must
# match the analysed code's names, which scoper.inc.php keeps unprefixed.
# Runs the projects' code (plugin-laravel boots the application), so never pass it secrets.
#
# Usage: bin/ci/test-phar-plugins.sh <psalm.phar>

set -e

phar=$(realpath "$1")
php -v

dir=$(mktemp -d)
trap 'rm -rf "$dir"' EXIT
cd "$dir"

# Sets $output. Exit code 2 only means issues were found; a crash exits with another one.
analyze_with_issues() {
    local status=0
    output=$(php "$phar" --root="$1" --no-cache --no-progress --output-format=compact) || status=$?
    echo "$output"
    [ "$status" -eq 0 ] || [ "$status" -eq 2 ]
}

# Psalm's own code names analysed classes: an ext-decimal Decimal may be cast to int
mkdir -p decimal/src
cat > decimal/src/Decimal.php <<'EOF'
<?php

namespace Decimal;

final class Decimal
{
}
EOF
cat > decimal/src/Money.php <<'EOF'
<?php

namespace App;

final class Money
{
    public static function cents(\Decimal\Decimal $amount): int
    {
        return (int) $amount;
    }
}
EOF
cat > decimal/psalm.xml <<'EOF'
<?xml version="1.0"?>
<psalm errorLevel="1" findUnusedCode="false">
    <projectFiles>
        <directory name="src"/>
    </projectFiles>
</psalm>
EOF
php "$phar" --root=decimal --no-cache --no-progress

# Bundled plugins must still match the analysed libraries: with plugin-phpunit working, FooTest is not reported as unused
cat > composer.json <<'EOF'
{"autoload-dev": {"psr-4": {"Tests\\": "tests/"}}}
EOF
composer require --dev --no-interaction phpunit/phpunit:^11
mkdir tests
cat > tests/FooTest.php <<'EOF'
<?php

namespace Tests;

final class FooTest extends \PHPUnit\Framework\TestCase
{
    public function testFoo(): void
    {
        $this->assertTrue(true);
    }
}
EOF
cat > psalm.xml <<'EOF'
<?xml version="1.0"?>
<psalm errorLevel="1" findUnusedCode="true">
    <projectFiles>
        <directory name="tests"/>
    </projectFiles>
</psalm>
EOF
php "$phar" --no-cache --no-progress

# plugin-laravel boots the project's application and works on its objects (Illuminate and Symfony classes, helpers)
composer create-project --no-scripts --no-interaction laravel/laravel:^12 laravel
mkdir -p laravel/app/Console/Commands
cat > laravel/app/Console/Commands/GreetCommand.php <<'EOF'
<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

final class GreetCommand extends Command
{
    protected $signature = 'app:greet {name}';

    public function handle(): void
    {
        $this->info((string) $this->argument('nmae'));
    }
}
EOF
cat > laravel/psalm.xml <<'EOF'
<?xml version="1.0"?>
<psalm errorLevel="8">
    <projectFiles>
        <directory name="app"/>
    </projectFiles>
    <plugins>
        <pluginClass class="Psalm\LaravelPlugin\Plugin">
            <failOnInternalError value="true"/>
        </pluginClass>
    </plugins>
</psalm>
EOF
# The plugin must report the misspelled argument
analyze_with_issues laravel
grep -q InvalidConsoleArgumentName <<< "$output"

# plugin-symfony matches the project's Symfony classes: it must report the mode that isn't an InputArgument constant
composer create-project --no-scripts --no-interaction symfony/skeleton:^7 symfony
mkdir -p symfony/src/Command
cat > symfony/src/Command/GreetCommand.php <<'EOF'
<?php

namespace App\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;

final class GreetCommand extends Command
{
    protected function configure(): void
    {
        $this->setDefinition([new InputArgument('name', 4)]);
    }
}
EOF
cat > symfony/psalm.xml <<'EOF'
<?xml version="1.0"?>
<psalm errorLevel="8">
    <projectFiles>
        <directory name="src"/>
    </projectFiles>
</psalm>
EOF
analyze_with_issues symfony
grep -q InvalidConsoleArgumentValue <<< "$output"
