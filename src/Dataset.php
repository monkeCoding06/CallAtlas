<?php

declare(strict_types=1);

namespace CallAtlas;

use CallAtlas\Import\DatabaseBuilder;
use PDO;
use PDOStatement;

/** Read-only access to one built lookup database. Every query is prepared and uses an index. */
final class Dataset
{
    private const RULE_COLUMNS = <<<'SQL'
        r.exact, r.pattern, r.continent, r.cq_zone, r.itu_zone, r.lat, r.lon, r.utc_offset, r.coordinates_overridden,
        e.id AS entity_id, e.cty_prefix, e.name AS entity_name, e.adif, e.is_dxcc, e.dxcc_name, e.dxcc_prefix,
        e.iso_code, e.country_name
        SQL;

    /** Upper bound for the candidate groups a partial prefix may expand to. */
    public const MAX_CANDIDATE_GROUPS = 64;

    /** @var array<string, PDOStatement> */
    private array $statements = [];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $rulesets = null;

    private function __construct(private readonly PDO $db, public readonly string $version)
    {
    }

    public static function open(string $path): self
    {
        try {
            $db = new PDO('sqlite:' . $path, options: [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                \Pdo\Sqlite::ATTR_OPEN_FLAGS => \Pdo\Sqlite::OPEN_READONLY,
            ]);
            $db->exec('PRAGMA query_only = ON');
            $meta = $db->query("SELECT key, value FROM meta WHERE key IN ('schema_version', 'dataset_version')")->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (\PDOException $e) {
            throw new DatasetUnavailable('Cannot open the lookup database: ' . $e->getMessage(), previous: $e);
        }
        if (($meta['schema_version'] ?? null) !== (string) DatabaseBuilder::SCHEMA_VERSION || !isset($meta['dataset_version'])) {
            throw new DatasetUnavailable('The lookup database has an unsupported schema.');
        }
        return new self($db, $meta['dataset_version']);
    }

    /** @return array<string, mixed>|null */
    public function exactCallsign(string $callsign): ?array
    {
        $statement = $this->statement('exact', 'SELECT ' . self::RULE_COLUMNS . ' FROM callsign_rule r JOIN entity e ON e.id = r.entity_id WHERE r.exact = 1 AND r.pattern = ?');
        $statement->execute([$callsign]);
        return $statement->fetch() ?: null;
    }

    /** The longest prefix rule that $callsign starts with. @return array<string, mixed>|null */
    public function longestPrefix(string $callsign): ?array
    {
        $prefixes = self::leadingSubstrings($callsign);
        $statement = $this->statement(
            'longest:' . count($prefixes),
            'SELECT ' . self::RULE_COLUMNS . ' FROM callsign_rule r JOIN entity e ON e.id = r.entity_id'
            . ' WHERE r.exact = 0 AND r.pattern IN (' . implode(',', array_fill(0, count($prefixes), '?')) . ')'
            . ' ORDER BY length(r.pattern) DESC LIMIT 1',
        );
        $statement->execute($prefixes);
        return $statement->fetch() ?: null;
    }

    public function isListedPrefix(string $prefix): bool
    {
        $statement = $this->statement('is-prefix', 'SELECT 1 FROM callsign_rule WHERE exact = 0 AND pattern = ?');
        $statement->execute([$prefix]);
        return $statement->fetchColumn() !== false;
    }

    /**
     * Prefixes and exact callsigns that are more specific than $prefix (they start with it),
     * grouped by everything a lookup reports. At most MAX_CANDIDATE_GROUPS rows.
     *
     * @return list<array<string, mixed>>
     */
    public function extensionsOf(string $prefix): array
    {
        $statement = $this->statement(
            'extensions',
            'SELECT ' . self::RULE_COLUMNS . ', COUNT(*) AS rule_count FROM callsign_rule r JOIN entity e ON e.id = r.entity_id'
            . ' WHERE (r.exact = 0 AND r.pattern > :prefix AND r.pattern < :upper)'
            . ' OR (r.exact = 1 AND r.pattern >= :prefix AND r.pattern < :upper)'
            . ' GROUP BY e.id, r.continent, r.cq_zone, r.itu_zone, r.lat, r.lon, r.utc_offset'
            . ' ORDER BY MIN(length(r.pattern)), MIN(r.pattern) LIMIT ' . self::MAX_CANDIDATE_GROUPS,
        );
        // "~" sorts after every character a pattern may contain (A-Z, 0-9, /).
        $statement->execute(['prefix' => $prefix, 'upper' => $prefix . '~']);
        return $statement->fetchAll();
    }

    /**
     * ADIF numbers of the entities that prefixes or exact callsigns starting with
     * $prefix belong to; a handful is enough to tell "one" from "several".
     *
     * @return list<int>
     */
    public function entitiesUnder(string $prefix): array
    {
        $statement = $this->statement(
            'entities-under',
            'SELECT DISTINCT e.adif FROM callsign_rule r JOIN entity e ON e.id = r.entity_id'
            . ' WHERE r.exact IN (0, 1) AND r.pattern >= :prefix AND r.pattern < :upper LIMIT 8',
        );
        $statement->execute(['prefix' => $prefix, 'upper' => $prefix . '~']);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Region rules for one DXCC entity that either $value starts with, or (when
     * $withExtensions is set) that start with $value.
     *
     * @return list<array<string, mixed>>
     */
    public function regionRules(int $adif, string $value, bool $withExtensions): array
    {
        $prefixes = self::leadingSubstrings($value);
        $sql = 'SELECT prefix, name, subdivision_code, ruleset_id FROM region_rule WHERE adif = ? AND (prefix IN ('
            . implode(',', array_fill(0, count($prefixes), '?')) . ')'
            . ($withExtensions ? ' OR (prefix > ? AND prefix < ?)' : '') . ')';
        $statement = $this->statement('regions:' . count($prefixes) . ':' . (int) $withExtensions, $sql);
        $parameters = [$adif, ...$prefixes];
        if ($withExtensions) {
            $parameters[] = $value;
            $parameters[] = $value . '~';
        }
        $statement->execute($parameters);
        return $statement->fetchAll();
    }

    /** @return array<string, mixed> */
    public function ruleset(string $id): array
    {
        if ($this->rulesets === null) {
            $this->rulesets = [];
            foreach ($this->db->query('SELECT * FROM region_ruleset') as $row) {
                $this->rulesets[$row['id']] = $row;
            }
        }
        return $this->rulesets[$id] ?? throw new \LogicException("Unknown region rule set $id.");
    }

    /**
     * @param list<string> $ids
     * @return list<array<string, string>>
     */
    public function sources(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $statement = $this->statement(
            'sources:' . count($ids),
            'SELECT id, name, url, license, attribution, version FROM source WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id',
        );
        $statement->execute($ids);
        return $statement->fetchAll();
    }

    /** @return array<string, string> */
    public function meta(): array
    {
        return $this->db->query('SELECT key, value FROM meta')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function pdo(): PDO
    {
        return $this->db;
    }

    /** OE2FOX → [O, OE, OE2, OE2F, OE2FO, OE2FOX] */
    private static function leadingSubstrings(string $value): array
    {
        $prefixes = [];
        for ($length = 1; $length <= strlen($value); $length++) {
            $prefixes[] = substr($value, 0, $length);
        }
        return $prefixes;
    }

    private function statement(string $key, string $sql): PDOStatement
    {
        return $this->statements[$key] ??= $this->db->prepare($sql);
    }
}
