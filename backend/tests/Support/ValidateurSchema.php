<?php

namespace Tests\Support;

use LogicException;
use stdClass;

/**
 * V4-04 — validateur JSON Schema minimal (aucune bibliothèque de schéma dans `composer.json`). Il ne connaît que les mots
 * ci-dessous et REFUSE tout autre : un mot ignoré en silence ferait passer un contrat non vérifié.
 */
final class ValidateurSchema
{
    private const ANNOTATIONS = ['description', 'title', 'default'];

    public function __construct(private readonly stdClass $racine) {}

    /** @return list<string> les écarts ; vide = conforme */
    public function ecarts(mixed $valeur, stdClass $schema, string $chemin = '$'): array
    {
        $e = [];
        foreach (get_object_vars($schema) as $mot => $attendu) {
            $ok = match ($mot) {
                '$ref' => $this->fusion($e, $this->ecarts($valeur, $this->definition($attendu), $chemin)),
                'type' => array_filter((array) $attendu, static fn (string $t): bool => self::estDuType($valeur, $t)) !== [],
                'const' => $valeur === $attendu,
                'enum' => in_array($valeur, $attendu, true),
                'pattern' => ! is_string($valeur) || preg_match('/' . str_replace('/', '\/', $attendu) . '/uD', $valeur) === 1,
                'minLength' => ! is_string($valeur) || mb_strlen($valeur) >= $attendu,
                'maxLength' => ! is_string($valeur) || mb_strlen($valeur) <= $attendu,
                'minimum' => ! is_int($valeur) || $valeur >= $attendu,
                'maximum' => ! is_int($valeur) || $valeur <= $attendu,
                'maxItems' => ! is_array($valeur) || count($valeur) <= $attendu,
                'items' => ! is_array($valeur) || $this->fusion($e, ...array_map(fn (int $i, mixed $v): array => $this->ecarts($v, $attendu, "{$chemin}[{$i}]"), array_keys($valeur), $valeur)),
                'required' => ! $valeur instanceof stdClass || array_diff($attendu, array_keys(get_object_vars($valeur))) === [],
                'properties' => ! $valeur instanceof stdClass || $this->fusion($e, ...array_map(
                    fn (string $k, stdClass $s): array => property_exists($valeur, $k) ? $this->ecarts($valeur->{$k}, $s, "{$chemin}.{$k}") : [],
                    array_keys(get_object_vars($attendu)),
                    array_values(get_object_vars($attendu)),
                )),
                'additionalProperties' => $attendu === false ? (! $valeur instanceof stdClass
                    || array_diff(array_keys(get_object_vars($valeur)), array_keys(get_object_vars($schema->properties))) === []) : throw new LogicException('additionalProperties : false seulement'),
                'anyOf' => array_filter($attendu, fn (stdClass $s): bool => $this->ecarts($valeur, $s, $chemin) === []) !== [],
                default => in_array($mot, self::ANNOTATIONS, true) ?: throw new LogicException("Mot de schéma non géré : {$mot}"),
            };
            if (! $ok) {
                $e[] = "{$chemin} : {$mot}";
            }
        }

        return $e;
    }

    public function definition(string $ref): stdClass
    {
        $nom = str_replace('#/$defs/', '', $ref);

        return $this->racine->{'$defs'}->{$nom} ?? throw new LogicException("Définition absente : {$ref}");
    }

    /**
     * @param  list<string>  $e
     * @param  list<string>  ...$autres
     */
    private function fusion(array &$e, array ...$autres): bool
    {
        $e = array_merge($e, ...$autres);

        return true;
    }

    private static function estDuType(mixed $v, string $type): bool
    {
        return match ($type) {
            'object' => $v instanceof stdClass,
            'array' => is_array($v),
            'string' => is_string($v),
            'integer' => is_int($v),
            'boolean' => is_bool($v),
            'null' => $v === null,
            default => throw new LogicException("Type non géré : {$type}"),
        };
    }
}
