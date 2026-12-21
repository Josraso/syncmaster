{include file=$sm_tpl_dir|cat:'conn_picker.tpl'}
<div class="panel">
    <div class="panel-heading">
        <i class="icon-lock"></i> Protegidos — {$sm_conn.name|escape:'html':'UTF-8'} <span class="badge">{$sm_rows|@count}</span>
    </div>
    <p>Productos con campos cambiados en esta tienda que la maestra ya no actualiza (política «Solo si no se cambió aquí»).
       Al quitar la protección, la próxima vez que la maestra envíe el producto vuelve a mandar en esos campos; con «y pedir reenvío» se lo pide ahora.</p>
    {if $sm_rows}
        <p>
            <a class="btn btn-default" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=protected&amp;sm_action=reset_resend&amp;all=1&amp;id_connection={$sm_conn.id_connection|intval}"
               data-sm-confirm="Se quitará la protección de TODOS los productos de la lista y se pedirán de nuevo a la maestra. ¿Seguir?">
                <i class="icon-unlock"></i> Quitar todas y pedir reenvío</a>
        </p>
        <table class="table">
            <thead><tr><th>Producto</th><th>Campos protegidos</th><th>Última sincronización</th><th class="text-right">Acciones</th></tr></thead>
            <tbody>
            {foreach from=$sm_rows item=r}
                <tr>
                    <td><a href="{$r.edit_url|escape:'html':'UTF-8'}" target="_blank">#{$r.local_id|intval} {$r.name|escape:'html':'UTF-8'}</a></td>
                    <td>
                        {foreach from=$r.fields item=f}
                            <a class="label label-warning" title="Quitar la protección de este campo"
                               href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=protected&amp;sm_action=reset&amp;master_id={$r.master_id|intval}&amp;field={$f.field|escape:'url'}&amp;id_connection={$sm_conn.id_connection|intval}">{$f.label|escape:'html':'UTF-8'} ×</a>
                        {/foreach}
                    </td>
                    <td>{$r.last_sync_fmt|escape:'html':'UTF-8'}</td>
                    <td class="text-right">
                        <div class="btn-group">
                            <a class="btn btn-default btn-sm" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=protected&amp;sm_action=reset&amp;master_id={$r.master_id|intval}&amp;id_connection={$sm_conn.id_connection|intval}">Quitar protección</a>
                            <a class="btn btn-default btn-sm" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=protected&amp;sm_action=reset_resend&amp;master_id={$r.master_id|intval}&amp;id_connection={$sm_conn.id_connection|intval}">y pedir reenvío</a>
                        </div>
                    </td>
                </tr>
            {/foreach}
            </tbody>
        </table>
    {else}
        <p class="text-muted">No hay productos protegidos.</p>
    {/if}
</div>
