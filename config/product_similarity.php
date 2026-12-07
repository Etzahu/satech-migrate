<?php

/**
 * Detección de productos/servicios parecidos al capturar una solicitud de alta.
 * Solo avisa: quien captura y quien revisa deciden si es un duplicado.
 */
return [

    /*
     * Calificación mínima (0 a 1) para avisar de un producto parecido.
     */
    'threshold' => 0.5,

    /*
     * Cuántos productos parecidos se muestran como máximo.
     */
    'limit' => 10,

    /*
     * Palabras que no distinguen un producto de otro.
     */
    'stopwords' => [
        'a', 'al', 'con', 'de', 'del', 'el', 'en', 'la', 'las', 'lo', 'los', 'o', 'para',
        'por', 'sin', 'tipo', 'u', 'un', 'una', 'unas', 'unos', 'y',
        'in', 'pulg', 'pulgada', 'pulgadas', 'plg',
    ],

    /*
     * Abreviaturas y sinónimos: la palabra de la izquierda se trata como la de la
     * derecha. Se comparan en singular, así que basta con escribir una forma.
     */
    'synonyms' => [
        'ac' => 'acero',
        'inox' => 'inoxidable',
        'galv' => 'galvanizado',
        'hex' => 'hexagonal',
        'diam' => 'diametro',
        'perno' => 'tornillo',
        'cople' => 'copla',
    ],

];
