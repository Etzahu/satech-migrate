<?php

namespace App\Services\ProductSimilarity;

use Illuminate\Support\Str;

/**
 * Convierte una descripción en las palabras que la distinguen, de modo que
 * "Tornillos de 1/8''" y "1/8 tornillo" den lo mismo: sin acentos ni
 * mayúsculas, sin palabras vacías, en singular y con las medidas unificadas.
 */
class DescriptionNormalizer
{
    /**
     * Unidades que se pegan a su número ("3 mm" → "3mm") y su forma única.
     * "gr" no está: en "ASTM A-193 gr. B7" es el grado, no gramos.
     *
     * @var array<string, string>
     */
    private const UNITS = [
        'mm' => 'mm', 'cm' => 'cm', 'm' => 'm', 'mt' => 'm', 'mts' => 'm',
        'kg' => 'kg', 'kgs' => 'kg', 'g' => 'g',
        'l' => 'l', 'lt' => 'l', 'lts' => 'l', 'ml' => 'ml',
        'lb' => 'lb', 'lbs' => 'lb', 'oz' => 'oz', 'psi' => 'psi',
        'hp' => 'hp', 'v' => 'v', 'w' => 'w',
    ];

    /**
     * @var array<string, true>|null
     */
    private ?array $stopwords = null;

    /**
     * @var array<string, string>|null
     */
    private ?array $synonyms = null;

    /**
     * @return list<string>
     */
    public function tokens(string $description): array
    {
        $text = mb_strtolower($description);
        $text = str_replace('ø', ' diametro ', $text);
        $text = Str::ascii($text);

        // Comillas de pulgadas y pies: 1/8'' y 1/8" son la misma medida que 1/8.
        $text = str_replace(['"', "'"], ' ', $text);

        // 6.500 y 6.5 son la misma medida.
        $text = preg_replace_callback(
            '/(\d+)\.(\d+)/',
            fn (array $match): string => rtrim($match[1].'.'.rtrim($match[2], '0'), '.'),
            $text,
        );

        $units = implode('|', array_keys(self::UNITS));
        $text = preg_replace_callback(
            '/(\d)\s*('.$units.')\b/',
            fn (array $match): string => $match[1].self::UNITS[$match[2]],
            $text,
        );

        // Fracción mixta: "2 1/2" y "2-1/2" son una sola medida, no 2 y 1/2.
        $text = preg_replace('/\b(\d+)(?:\s+|-)(\d+\/\d+)/', '$1-$2', $text);

        preg_match_all('/\d+-\d+\/\d+|[a-z0-9]+(?:[\/.][0-9]+)*/', $text, $matches);

        $tokens = [];

        foreach ($matches[0] as $word) {
            if ($this->isStopword($word) || (strlen($word) === 1 && ctype_alpha($word))) {
                continue;
            }

            $tokens[$this->canonical($word)] = true;
        }

        // PHP vuelve enteros las llaves numéricas ("193" → 193).
        return array_map(strval(...), array_keys($tokens));
    }

    /**
     * Las medidas (todo lo que lleva un número) distinguen más que las palabras.
     */
    public function isMeasure(string $token): bool
    {
        return (bool) preg_match('/\d/', $token);
    }

    /**
     * Raíz en singular y sin la vocal final, para que coincidan plural y
     * singular, masculino y femenino: tornillos/tornillo → tornill,
     * cables/cable → cabl, roscada/roscado → roscad, luces/luz → luz.
     */
    public function stem(string $word): string
    {
        if (! ctype_alpha($word) || strlen($word) < 4) {
            return $word;
        }

        if (str_ends_with($word, 'ces')) {
            return substr($word, 0, -3).'z';
        }

        if (str_ends_with($word, 's')) {
            $word = substr($word, 0, -1);
        }

        if (strlen($word) > 3 && in_array(substr($word, -1), ['a', 'e', 'i', 'o', 'u'], true)) {
            $word = substr($word, 0, -1);
        }

        return $word;
    }

    private function canonical(string $word): string
    {
        $stem = $this->stem($word);

        return $this->synonyms()[$stem] ?? $stem;
    }

    private function isStopword(string $word): bool
    {
        $this->stopwords ??= array_fill_keys(config('product_similarity.stopwords', []), true);

        return isset($this->stopwords[$word]);
    }

    /**
     * @return array<string, string>
     */
    private function synonyms(): array
    {
        if ($this->synonyms === null) {
            $this->synonyms = [];

            foreach (config('product_similarity.synonyms', []) as $word => $meaning) {
                $this->synonyms[$this->stem(Str::ascii(mb_strtolower($word)))] = $this->stem(Str::ascii(mb_strtolower($meaning)));
            }
        }

        return $this->synonyms;
    }
}
