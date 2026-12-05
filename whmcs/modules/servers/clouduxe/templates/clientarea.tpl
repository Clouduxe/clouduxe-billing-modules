{* Clouduxe service details for the client area. Variables come from Module::clientArea() under $cx. *}
<div class="cx-service">
    {if !$cx.ready}
        <p>{$cx.statusLabel|escape}</p>
    {else}
        <table class="table table-sm">
            <tbody>
            {foreach from=$cx.fields key=label item=value}
                <tr>
                    <th scope="row">{$label|escape}</th>
                    <td>{$value|escape}</td>
                </tr>
            {/foreach}
            {if $cx.usage}
                <tr>
                    <th scope="row">Traffic this period</th>
                    <td>{$cx.usage.used|escape} of {$cx.usage.allowance|escape}{if $cx.usage.periodEnd} (until {$cx.usage.periodEnd|escape}){/if}</td>
                </tr>
            {/if}
            </tbody>
        </table>

        {if $cx.canPower}
            <p class="text-muted">Use the actions menu to restart, boot or shut down your server.</p>
        {/if}

        {if $cx.canRebuild}
            <div class="cx-rebuild">
                <h4>Reinstall the operating system</h4>
                <p>This erases everything on the server's disk. Your new login details are not shown here: our team will send them to you.</p>
                {if $cx.images}
                    <form method="post" action="clientarea.php?action=productdetails" onsubmit="return confirm('Reinstall erases everything on the disk. Continue?');">
                        <input type="hidden" name="token" value="{$token}" />
                        <input type="hidden" name="id" value="{$serviceid|escape}" />
                        <input type="hidden" name="modop" value="custom" />
                        <input type="hidden" name="a" value="clientReinstall" />
                        <select name="cx_image" class="form-control" required>
                            {foreach from=$cx.images key=imageId item=imageName}
                                <option value="{$imageId|escape}">{$imageName|escape}</option>
                            {/foreach}
                        </select>
                        <button type="submit" class="btn btn-danger">Reinstall</button>
                    </form>
                {/if}

                <h4>Reset the root password</h4>
                <form method="post" action="clientarea.php?action=productdetails" onsubmit="return confirm('Reset the root password now?');">
                    <input type="hidden" name="token" value="{$token}" />
                    <input type="hidden" name="id" value="{$serviceid|escape}" />
                    <input type="hidden" name="modop" value="custom" />
                    <input type="hidden" name="a" value="clientResetPassword" />
                    <button type="submit" class="btn btn-default">Reset password</button>
                </form>
            </div>
        {/if}
    {/if}
</div>
