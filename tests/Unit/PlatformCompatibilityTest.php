<?php

declare(strict_types=1);

namespace HiraleAsyncIndex\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each case runs in its own PHP process, because a class that PHP cannot link
 * is a fatal error, and the parent classes differ between Maho and OpenMage.
 */
class PlatformCompatibilityTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../app/code/community/Hirale/AsyncIndex';

    /**
     * The parent signatures of Maho ce5e98d46 and OpenMage 20.x, for each core method that the module overrides.
     *
     * @return array<string, array{string}>
     */
    public static function coreParents(): array
    {
        return [
            'maho' => [<<<'PHP'
                class Mage_Core_Model_Abstract { protected function _afterSave() { return $this; } }
                class Mage_Core_Model_Config_Data extends Mage_Core_Model_Abstract {}
                class Mage_Index_Model_Indexer
                {
                    public function indexEvents(?string $entity = null, ?string $type = null): static { return $this; }
                    public function processEntityAction(\Maho\DataObject $entity, string $entityType, string $eventType): Mage_Index_Model_Indexer { return $this; }
                }
                class Mage_Index_Model_Process { public function reindexEverything(): static { return $this; } }
                PHP],
            'openmage' => [<<<'PHP'
                class Mage_Core_Model_Abstract { protected function _afterSave() { return $this; } }
                class Mage_Core_Model_Config_Data extends Mage_Core_Model_Abstract {}
                class Mage_Index_Model_Indexer
                {
                    public function indexEvents($entity = null, $type = null) { return $this; }
                    public function processEntityAction(Varien_Object $entity, $entityType, $eventType): Mage_Index_Model_Indexer { return $this; }
                }
                class Mage_Index_Model_Process { public function reindexEverything() { return $this; } }
                PHP],
        ];
    }

    #[DataProvider('coreParents')]
    public function testCoreOverridesLinkAgainstTheParentSignatures(string $parents): void
    {
        $classes = [
            'Hirale_AsyncIndex_Model_Indexer' => self::MODULE . '/Model/Indexer.php',
            'Hirale_AsyncIndex_Model_Process' => self::MODULE . '/Model/Process.php',
            'Hirale_AsyncIndex_Model_System_Config_Backend_Enabled' => self::MODULE . '/Model/System/Config/Backend/Enabled.php',
        ];

        $script = $parents . "\n";
        foreach ($classes as $class => $file) {
            $script .= sprintf("require %s;\necho %s::class, \"\\n\";\n", var_export(realpath($file), true), $class);
        }

        self::assertSame(implode("\n", array_keys($classes)) . "\n", $this->runPhp($script));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ddlClasses(): array
    {
        return [
            'maho without varien aliases' => [<<<'PHP'
                namespace Maho\Db\Ddl { class Table { const TYPE_INTEGER = 'maho:integer'; const TYPE_SMALLINT = 'maho:smallint'; const TYPE_TEXT = 'maho:text'; const TYPE_TIMESTAMP = 'maho:datetime'; } }
                namespace Maho\Db\Adapter { interface AdapterInterface { const INDEX_TYPE_UNIQUE = 'maho:unique'; } }
                PHP, 'maho:'],
            'openmage' => [<<<'PHP'
                namespace { class Varien_Db_Ddl_Table { const TYPE_INTEGER = 'varien:integer'; const TYPE_SMALLINT = 'varien:smallint'; const TYPE_TEXT = 'varien:text'; const TYPE_TIMESTAMP = 'varien:timestamp'; } }
                namespace { interface Varien_Db_Adapter_Interface { const INDEX_TYPE_UNIQUE = 'varien:unique'; } }
                PHP, 'varien:'],
        ];
    }

    #[DataProvider('ddlClasses')]
    public function testSetupScriptsUseTheDdlClassesThePlatformHas(string $ddl, string $prefix): void
    {
        $setup = <<<'PHP'
            namespace {
                final class FakeDdlTable
                {
                    public function __construct(public string $name) {}
                    public function addColumn(string $name, string $type, $size = null, array $options = [], ?string $comment = null): self { FakeSetup::$types[] = $type; return $this; }
                    public function addIndex(string $name, array $fields, array $options = []): self { if (isset($options['type'])) { FakeSetup::$types[] = $options['type']; } return $this; }
                    public function setComment(string $comment): self { return $this; }
                }
                final class FakeConnection
                {
                    private array $tables = [];
                    public function isTableExists(string $table): bool { return isset($this->tables[$table]); }
                    public function tableColumnExists(string $table, string $column): bool { return false; }
                    public function newTable(string $table): FakeDdlTable { return new FakeDdlTable($table); }
                    public function createTable(FakeDdlTable $table): void { $this->tables[$table->name] = true; }
                    public function addColumn(string $table, string $column, array $definition): void { FakeSetup::$types[] = $definition['type']; }
                }
                final class FakeSetup
                {
                    public static array $types = [];
                    private FakeConnection $connection;
                    public function __construct() { $this->connection = new FakeConnection(); }
                    public function startSetup(): void {}
                    public function endSetup(): void {}
                    public function getConnection(): FakeConnection { return $this->connection; }
                    public function getTable(string $alias): string { return str_replace('/', '_', $alias); }
                    public function getIdxName(string $table, array $fields, string $type = ''): string { return 'IDX_' . implode('_', $fields); }
                    public function run(string $file): void { include $file; }
                }
                $setup = new FakeSetup();
                $setup->run(%s);
                $setup->run(%s);
                echo json_encode(array_values(array_unique(FakeSetup::$types))), "\n";
            }
            PHP;
        $dir = self::MODULE . '/sql/hirale_asyncindex_setup';
        $script = $ddl . "\n" . sprintf(
            $setup,
            var_export(realpath($dir . '/install-1.1.0.php'), true),
            var_export(realpath($dir . '/upgrade-1.1.0-1.2.0.php'), true),
        );

        $types = json_decode($this->runPhp($script), true, flags: JSON_THROW_ON_ERROR);

        self::assertNotEmpty($types);
        foreach ($types as $type) {
            self::assertStringStartsWith($prefix, $type);
        }
        self::assertContains($prefix . 'unique', $types);
        self::assertContains($prefix . 'smallint', $types);
    }

    private function runPhp(string $code): string
    {
        $file = tempnam(sys_get_temp_dir(), 'asyncindex-compat-');
        self::assertIsString($file);
        file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\n" . $code);

        try {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $output, $exitCode);
        } finally {
            unlink($file);
        }

        $result = implode("\n", $output) . "\n";
        self::assertSame(0, $exitCode, $result);

        return $result;
    }
}
