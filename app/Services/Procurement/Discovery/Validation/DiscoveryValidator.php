<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Validation;

use App\Services\Procurement\Discovery\Taxonomy\Taxonomy;
use App\Services\Procurement\Discovery\Text;
use DomainException;
use Opis\JsonSchema\CompliantValidator;
use stdClass;

/**
 * @phpstan-type Evidence array{fragment:string,quote:string|null}
 * @phpstan-type Proposal array{kind:string,code:?string,label:string,reason:string,confidence:float,evidence:Evidence}
 * @phpstan-type Node array{id:string,kind:string,label:string,quantity:?string,unit:?string,evidence:Evidence}
 * @phpstan-type Edge array{from:string,to:string,relation:string,evidence:Evidence}
 * @phpstan-type Response array{schema:string,outcome:string,excluded_code:?string,evidence?:Evidence,summary:string,terms:list<Proposal>,nodes:list<Node>,edges:list<Edge>}
 */
final class DiscoveryValidator
{
    private readonly stdClass $schema;

    public function __construct()
    {
        $json = file_get_contents(__DIR__.'/document-discovery.v1.schema.json');
        $schema = json_decode((string) $json, flags: JSON_THROW_ON_ERROR);
        $this->schema = $schema instanceof stdClass ? $schema : throw new DomainException('invalid_contract');
    }

    /**
     * @param  array<string,string>  $fragments
     * @param  array{dictionary:list<array<string,mixed>>,blacklist:list<array<string,mixed>>}  $sent
     */
    public function validate(string $json, array $fragments, array $sent, Taxonomy $current): ValidatedResult
    {
        if (strlen($json) > 65536) {
            throw new DomainException('response_too_large');
        }
        $object = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
        $this->checkKeys($json);
        // Strict AgentHub schemas require an explicit null for an absent optional key.
        if ($object instanceof stdClass && property_exists($object, 'evidence') && $object->evidence === null) {
            unset($object->evidence);
            $json = Text::json($object);
        }
        if (! (new CompliantValidator)->validate($object, $this->schema)->isValid()) {
            throw new DomainException('invalid_schema');
        }
        /** @var Response $data */
        $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        $outcome = Outcome::from($data['outcome']);
        if ($outcome === Outcome::Excluded) {
            $code = $data['excluded_code'];
            if (! self::listed($sent['blacklist'], 'type', $code) || ! $current->forbiddenType($code)) {
                throw new DomainException('invalid_exclusion');
            }
            $this->evidence($data['evidence'] ?? throw new DomainException('missing_evidence'), $fragments);
        }
        if ($outcome === Outcome::Found && Text::spaces($data['summary']) === '') {
            throw new DomainException('empty_summary');
        }
        $this->graph($data['nodes'], $data['edges'], $fragments);
        $taxonomy = clone $current;
        $mentions = [];
        $accepted = [];
        foreach ($data['terms'] as $term) {
            $code = $term['code'];
            if ($code !== null && ! self::listed($sent['dictionary'], $term['kind'], $code)) {
                if ($term['kind'] === 'tag' && self::listed($sent['blacklist'], 'tag', $code)) {
                    continue;
                }
                throw new DomainException('unknown_code');
            }
            $evidence = $this->evidence($term['evidence'], $fragments);
            $label = Text::mask($term['label']);
            $reason = Text::mask($term['reason']);
            if (Text::spaces($reason) === '') {
                throw new DomainException('missing_reason');
            }
            try {
                $resolution = $taxonomy->resolve($term['kind'], $code, $label, $reason);
            } catch (DomainException $error) {
                if ($term['kind'] === 'tag' && $error->getMessage() === 'blacklisted_term') {
                    continue;
                }
                throw $error;
            }
            $accepted[] = $term;
            $mentions[] = ['resolution' => $resolution, 'confidence' => $term['confidence'], 'evidence' => $evidence, 'label' => $label, 'reason' => $reason];
        }
        $data['terms'] = $accepted;
        array_walk_recursive($data, static function (mixed &$value, string|int $key): void {
            if (is_string($value)) {
                if (str_contains($value, "\0")) {
                    throw new DomainException('invalid_text');
                }
                $masked = Text::mask($value);
                if ($masked !== $value && ! in_array($key, ['quote', 'summary', 'label', 'reason', 'quantity', 'unit'], true)) {
                    throw new DomainException('sensitive_identifier');
                }
                $value = $masked;
            }
        });
        if ($outcome === Outcome::Found) {
            array_unshift($data['nodes'], ['id' => 'root', 'kind' => 'document']);
        }

        return new ValidatedResult($outcome, $data['summary'], $data, $mentions);
    }

    /** @param list<array<string,mixed>> $entries */
    private static function listed(array $entries, string $kind, ?string $code): bool
    {
        foreach ($entries as $entry) {
            if ($entry['kind'] === $kind && $entry['code'] === $code) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Evidence  $evidence
     * @param  array<string,string>  $fragments
     * @return array{fragment:string,quote:string}
     */
    private function evidence(array $evidence, array $fragments): array
    {
        $key = $evidence['fragment'];
        $quote = Text::spaces($evidence['quote'] ?? '');
        if ($quote === '' || ! isset($fragments[$key]) || ! str_contains(Text::spaces($fragments[$key]), $quote)) {
            throw new DomainException('unverified_quote');
        }

        return ['fragment' => $key, 'quote' => Text::mask($quote)];
    }

    /**
     * @param  list<Node>  $nodes
     * @param  list<Edge>  $edges
     * @param  array<string,string>  $fragments
     */
    private function graph(array $nodes, array $edges, array $fragments): void
    {
        $kinds = ['root' => 'document'];
        foreach ($nodes as $node) {
            $this->evidence($node['evidence'], $fragments);
            if (isset($kinds[$node['id']])) {
                throw new DomainException('duplicate_node');
            }
            $kinds[$node['id']] = $node['kind'];
        }
        $seen = $children = [];
        foreach ($edges as $edge) {
            $this->evidence($edge['evidence'], $fragments);
            $from = $edge['from'];
            $to = $edge['to'];
            $a = $kinds[$from] ?? null;
            $b = $kinds[$to] ?? null;
            $key = $from.':'.$edge['relation'].':'.$to;
            if ($from === $to || ! $a || ! $b || isset($seen[$key]) || ! match ($edge['relation']) {
                'contains' => in_array($a, ['document', 'table', 'row', 'image', 'screenshot'], true) && $to !== 'root',
                'depicts' => in_array($a, ['image', 'screenshot'], true) && in_array($b, ['product', 'material', 'service', 'organization'], true),
                'requires' => in_array($a, ['document', 'table', 'row', 'requirement'], true) && in_array($b, ['product', 'material', 'service', 'requirement'], true),
                'supports' => $b === 'requirement',
                'references' => $a === 'document' && $b === 'document',
                default => false,
            }) {
                throw new DomainException('invalid_edge');
            }
            $seen[$key] = true;
            if ($edge['relation'] === 'contains') {
                $children[$from][] = $to;
            }
        }
        $done = [];
        foreach ($nodes as $node) {
            $this->visit($node['id'], $children, [], $done);
        }
    }

    /** @param array<string,list<string>> $children
     * @param  array<string,true>  $path
     * @param  array<string,true>  $done
     */
    private function visit(string $id, array $children, array $path, array &$done): void
    {
        if (isset($path[$id])) {
            throw new DomainException('contains_cycle');
        }
        if (isset($done[$id])) {
            return;
        }
        $path[$id] = true;
        foreach ($children[$id] ?? [] as $child) {
            $this->visit($child, $children, $path, $done);
        }
        $done[$id] = true;
    }

    // json_decode checks grammar first, but loses duplicate keys, including escaped ones.
    private function checkKeys(string $json): void
    {
        $stack = [];
        $depth = -1;
        for ($i = 0; $i < strlen($json); $i++) {
            if ($json[$i] === '{') {
                $stack[++$depth] = [];
            } elseif ($json[$i] === '}') {
                $depth--;
            } elseif ($json[$i] === '"') {
                $start = $i;
                while ($json[++$i] !== '"') {
                    if ($json[$i] === '\\') {
                        $i++;
                    }
                }
                $next = $i + 1 + strspn($json, " \t\r\n", $i + 1);
                if (($json[$next] ?? '') === ':') {
                    /** @var string $key */
                    $key = json_decode(substr($json, $start, $i - $start + 1), flags: JSON_THROW_ON_ERROR);
                    if (isset($stack[$depth][$key])) {
                        throw new DomainException('duplicate_key');
                    }
                    $stack[$depth][$key] = true;
                }
            }
        }
    }
}
