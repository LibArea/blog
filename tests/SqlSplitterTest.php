<?php

declare(strict_types=1);

use App\Services\Backup\RestoreService;
use PHPUnit\Framework\TestCase;

/**
 * Разбор дампа на отдельные запросы.
 *
 * От этого зависит восстановление: наивный explode(';') рвёт INSERT, где
 * в тексте поста встречается точка с запятой, и база восстанавливается
 * наполовину.
 */
final class SqlSplitterTest extends TestCase
{
    public function testSplitsPlainStatements(): void
    {
        $statements = RestoreService::splitStatements("SET NAMES utf8mb4;\nDROP TABLE IF EXISTS `posts`;\n");

        $this->assertSame(['SET NAMES utf8mb4', 'DROP TABLE IF EXISTS `posts`'], $statements);
    }

    public function testKeepsSemicolonInsideString(): void
    {
        $sql = "INSERT INTO `posts` VALUES ('текст; с точкой с запятой', 'второй; тоже');";

        $this->assertSame(
            ["INSERT INTO `posts` VALUES ('текст; с точкой с запятой', 'второй; тоже')"],
            RestoreService::splitStatements($sql)
        );
    }

    public function testHandlesEscapedQuotes(): void
    {
        $sql = "INSERT INTO t VALUES ('он сказал \\'да\\'; и ушёл');\nSELECT 1;";

        $statements = RestoreService::splitStatements($sql);

        $this->assertCount(2, $statements);
        $this->assertStringContainsString("\\'да\\'", $statements[0]);
        $this->assertSame('SELECT 1', $statements[1]);
    }

    public function testHandlesDoubledQuotes(): void
    {
        $sql = "INSERT INTO t VALUES ('it''s; fine');";

        $this->assertSame(["INSERT INTO t VALUES ('it''s; fine')"], RestoreService::splitStatements($sql));
    }

    public function testBacktickIdentifiersWithSemicolonAreNotSplit(): void
    {
        $sql = "SELECT `weird;name` FROM `table;name`;";

        $this->assertSame(['SELECT `weird;name` FROM `table;name`'], RestoreService::splitStatements($sql));
    }

    public function testSkipsLineAndBlockComments(): void
    {
        $sql = "-- комментарий; с точкой с запятой\nSELECT 1;\n/* блок; комментарий */\nSELECT 2;\n";

        $this->assertSame(['SELECT 1', 'SELECT 2'], RestoreService::splitStatements($sql));
    }

    public function testTrailingStatementWithoutSemicolonIsKept(): void
    {
        $this->assertSame(['SELECT 1'], RestoreService::splitStatements('SELECT 1'));
    }

    public function testEmptySqlGivesNoStatements(): void
    {
        $this->assertSame([], RestoreService::splitStatements("  \n\n  "));
    }

    public function testKeepsExecutableDirectivesLikeNgramParser(): void
    {
        $sql = "CREATE TABLE `posts` (
  `search_text` text,
  FULLTEXT KEY `ft_search_text` (`search_text`) /*!50100 WITH PARSER `ngram` */
) ENGINE=InnoDB;";

        $statements = RestoreService::splitStatements($sql);

        $this->assertCount(1, $statements);
        $this->assertStringContainsString('/*!50100 WITH PARSER `ngram` */', $statements[0]);
    }
}
