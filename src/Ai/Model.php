<?php
declare(strict_types=1);

namespace App\Ai;

/** Ein Sprachmodell, das die KI-Funktionen im Postfach bedient (Claude oder ein OpenAI-kompatibler Dienst). */
interface Model
{
    /**
     * Sendet eine Anfrage und liefert den Antworttext.
     *
     * @param array|null $schema JSON-Schema der gewünschten Antwort (die Antwort ist dann JSON)
     */
    public function complete(string $system, string $user, int $maxTokens = 8000, string $effort = 'low', ?array $schema = null): string;

    /** Prüft Zugang und Modell; liefert ['model' => …, 'name' => …]. */
    public function test(): array;

    /** Verfügbare Modelle des Dienstes (IDs), soweit er sie nennt. */
    public function models(): array;

    /** Eingestelltes Modell. */
    public function model(): string;

    /** Name des Anbieters für Meldungen, z. B. „Claude“ oder „Mistral“. */
    public function label(): string;
}
