<?php

/**
 * The least of HostBill's HostingModule the entry class needs, as the HostBill OOP dev kit's samples use it: the
 * database connection, the account HostBill loaded, and addInfo() and addError(). Tests only.
 */
abstract class HostingModule
{
    /** @var mixed */
    public $db = null;

    /** @var array<string, mixed> */
    public $account_details = [];

    /** @var list<string> */
    public array $errors = [];

    /** @var list<string> */
    public array $infos = [];

    public function addError($message)
    {
        $this->errors[] = (string) $message;
    }

    public function addInfo($message)
    {
        $this->infos[] = (string) $message;
    }
}
