<?php

namespace App\Crm\Doublons;

use stdClass;

/**
 * Ce qu'une opposition a déjà vu, gardé d'un essai à l'autre : la base peut l'annuler juste après qu'une fiche a changé d'adresse, et l'essai
 * suivant ne la trouverait plus. À créer HORS de la transaction rejouée.
 */
final class FichesVues
{
    /** @var array<string, array<int, stdClass>> par espace, les fiches telles que lues la première fois */
    public array $fiches = [];

    /** @var array<int, stdClass> fiches presse à cette adresse, ou reliées à l'une de ces fiches, corbeille comprise (`phone`, `nom`, `created_at`) : peut-être celles d'un autre */
    public array $presse = [];

    /** @var array<string, stdClass> par espace, ce qu'il retient des transmissions disparues de cette adresse (`depuis`, `autre_nom`, `ecartee`) */
    public array $traces = [];

    /** @var list<string> */
    public array $telephones = [];

    /** @var list<string> */
    public array $clesNom = [];

    /** @param  array<int, stdClass>  $lues  par identifiant */
    public function noter(string $espace, array $lues): void
    {
        $this->fiches[$espace] = ($this->fiches[$espace] ?? []) + $lues;
    }

    /** @return list<int> */
    public function ids(string $espace): array
    {
        return array_keys($this->fiches[$espace] ?? []);
    }

    /**
     * @param  list<string>  $telephones
     * @param  list<string>  $clesNom
     */
    public function noterPersonne(array $telephones, array $clesNom): void
    {
        $this->telephones = array_values(array_unique([...$this->telephones, ...$telephones]));
        $this->clesNom = array_values(array_unique([...$this->clesNom, ...$clesNom]));
    }
}
