<?php
declare(strict_types=1);

namespace Ls\Core\Code;

/**
 * Converts PascalCase strings (e.g. entity and operation names of the Commerce Service WSDL) to other cases.
 *
 * Replacement for the abandoned nabil1337/case-helper library, which no longer works on PHP 8.5+
 * ("case X;" syntax). It reproduces the library's PascalCase conversions exactly, because the generated
 * Omni and Replication classes depend on the produced names.
 */
class PascalCaseHelper
{
    /**
     * Matches every uppercase letter or digit that is not the first character
     */
    private const SEPARATOR_PATTERN = '/((?<=[^$])[A-Z0-9])/';

    /**
     * ReplEcommItem => replEcommItem
     *
     * @param string $str
     * @return string
     */
    public function toCamelCase($str)
    {
        return lcfirst((string)$str);
    }

    /**
     * ReplEcommItem => Repl_Ecomm_Item (the case of the letters is kept)
     *
     * @param string $str
     * @return string
     */
    public function toSnakeCase($str)
    {
        return preg_replace(self::SEPARATOR_PATTERN, '_$1', (string)$str);
    }

    /**
     * ReplEcommItem => REPL_ECOMM_ITEM
     *
     * @param string $str
     * @return string
     */
    public function toScreamingSnakeCase($str)
    {
        return strtoupper($this->toSnakeCase($str));
    }
}
