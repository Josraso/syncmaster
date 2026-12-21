{include file=$sm_tpl_dir|cat:'conn_picker.tpl'}
<form method="post" action="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=tax&amp;id_connection={$sm_conn.id_connection|intval}">
    <div class="panel">
        <div class="panel-heading">
            <i class="icon-money"></i> IVA y precio — {$sm_conn.name|escape:'html':'UTF-8'}
            <span class="panel-heading-action">
                <a class="list-toolbar-btn" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=tax&amp;refresh=1&amp;id_connection={$sm_conn.id_connection|intval}" title="Volver a leer la maestra"><i class="process-icon-refresh"></i></a>
            </span>
        </div>
        <p>Cada grupo de IVA de la maestra{if $sm_master_country} ({$sm_master_country|escape:'html':'UTF-8'}){/if} se guarda en esta tienda con el grupo que elijas
           (los porcentajes de esta tienda son los de {$sm_country|escape:'html':'UTF-8'}). Un producto con un grupo sin equivalencia no se importa y queda avisado en «Registros».</p>
        {if $sm_rows}
            <table class="table">
                <thead><tr><th>Grupo en la maestra</th><th>%</th><th>Grupo en esta tienda</th></tr></thead>
                <tbody>
                {foreach from=$sm_rows item=r}
                    <tr>
                        <td>{$r.master.name|escape:'html':'UTF-8'}{if !$r.master.active} <span class="label label-default">inactivo</span>{/if}</td>
                        <td>{$r.master.rate|floatval} %</td>
                        <td>
                            <select name="tax_map[{$r.master.id|intval}]" class="form-control" style="max-width:420px">
                                <option value="">— Sin equivalencia (se retiene el producto) —</option>
                                <option value="0"{if $r.selected === '0'} selected{/if}>Sin IVA</option>
                                {foreach from=$sm_local item=l}
                                    <option value="{$l.id|intval}"{if $r.selected == $l.id || ($r.selected === '' && $r.suggested == $l.id)} selected{/if}>{$l.name|escape:'html':'UTF-8'} ({$l.rate|floatval} %){if $r.selected === '' && $r.suggested == $l.id} — propuesto{/if}</option>
                                {/foreach}
                            </select>
                        </td>
                    </tr>
                {/foreach}
                </tbody>
            </table>
        {else}
            <div class="alert alert-warning">No hay grupos de IVA de la maestra. Pulsa el botón de actualizar de arriba cuando la maestra responda.</div>
        {/if}

        <h4>Precio con otro IVA</h4>
        <div class="radio"><label><input type="radio" name="price_mode" value="excl"{if $sm_conn.price_mode != 'incl'} checked{/if}>
            <strong>Mantener el precio sin IVA</strong> (por defecto): 100 € sin IVA son 100 € sin IVA aquí; el precio final cambia con el IVA de esta tienda.</label></div>
        <div class="radio"><label><input type="radio" name="price_mode" value="incl"{if $sm_conn.price_mode == 'incl'} checked{/if}>
            <strong>Mantener el precio final</strong>: se recalcula la base sin IVA para que el cliente pague lo mismo que en la maestra (también combinaciones y precios especiales).</label></div>

        <div class="panel-footer">
            <button type="submit" name="submitSmTax" value="1" class="btn btn-default pull-right"><i class="process-icon-save"></i> Guardar</button>
        </div>
    </div>
</form>
