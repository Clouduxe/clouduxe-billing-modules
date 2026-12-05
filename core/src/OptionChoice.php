<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * A plan or an operating system chosen by a configurable option, checked against the product's allow-list. The option
 * value comes from an order form, so it is never trusted on its own: it is used only when it is the product's own
 * default or appears in the product's allow-list, which only you set. Anything else is refused, never swapped for the
 * default, because your customer may have paid for what they picked.
 */
final class OptionChoice
{
    /**
     * Reads an allow-list setting: ids separated by commas, spaces or new lines.
     *
     * @return list<string>
     */
    public static function list(?string $setting): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', trim((string) $setting)) ?: [] as $id) {
            if ($id !== '') {
                $out[$id] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * @param string|null $chosen    the option's value, or null when no option chose anything
     * @param string      $default   the product's own setting
     * @param string|null $allowList the product's allow-list setting
     * @param string      $what      "plan" or "operating system", for the messages
     * @throws ModuleException when the chosen value is neither the default nor on the allow-list
     */
    public static function pick(?string $chosen, string $default, ?string $allowList, string $what): string
    {
        $chosen = $chosen === null ? null : trim($chosen);
        if ($chosen === null || $chosen === '' || $chosen === trim($default)) {
            return trim($default);
        }
        if (in_array($chosen, self::list($allowList), true)) {
            return $chosen;
        }
        throw ModuleException::refused(
            'Refused: a configurable option chose the ' . $what . ' "' . substr($chosen, 0, 100) . '", which is not on this product\'s allowed ' . $what . ' list. Add it to the product\'s allowed list if it is one you sell, or correct the option\'s values.',
            ErrorCatalog::CUSTOMER_GENERIC,
            'cx_option_not_allowed',
        );
    }

    /**
     * Refuses an option that is not a select (or radio) option: a text field lets your customer type any value.
     *
     * @throws ModuleException
     */
    public static function refuseFreeText(string $optionName, string $what): never
    {
        throw ModuleException::refused(
            'Refused: the configurable option "' . substr($optionName, 0, 60) . '" would choose the ' . $what . ', but it is not a select or radio option. Only an option with values you defined can choose the ' . $what . '.',
            ErrorCatalog::CUSTOMER_GENERIC,
            'cx_option_free_text',
        );
    }
}
