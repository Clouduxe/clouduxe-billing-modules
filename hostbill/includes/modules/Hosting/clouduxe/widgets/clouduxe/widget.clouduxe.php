<?php

/**
 * The client area's Server widget: status, addresses, OS and traffic, read only. Shaped as the HostBill OOP dev
 * kit's rebootsample widget: clientFunction() gets the account's module and answers a template and its variables.
 */
class widget_clouduxe extends HostingWidget
{
    protected $description = 'Shows your customer the server\'s status, addresses, OS and traffic this period.';
    protected $widgetfullname = 'Server';

    public function clientFunction(&$module)
    {
        $data = $module instanceof clouduxe
            ? $module->cxCustomerView()
            : ['ready' => false, 'message' => 'This service is not available right now.', 'status' => '', 'fields' => [], 'usage' => null];
        return ['server.tpl', ['cx' => $data]];
    }
}
