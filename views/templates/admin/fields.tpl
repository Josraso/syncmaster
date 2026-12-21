{include file=$sm_tpl_dir|cat:'conn_picker.tpl'}
<form method="post" action="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=fields&amp;id_connection={$sm_conn.id_connection|intval}" class="form-horizontal">
    <div class="panel">
        <div class="panel-heading"><i class="icon-list"></i> Campos — {$sm_conn.name|escape:'html':'UTF-8'}</div>
        {if $sm_role == 'master'}
            <p>Marca qué se envía a esta tienda hija. En el precio puedes aplicar una regla solo para esta tienda (en las combinaciones solo se aplican los porcentajes).
               Si cambias los precios especiales o la regla de precio, se reenvían todos sus productos.</p>
        {else}
            <p>Qué hacer con cada campo cuando la maestra <strong>actualiza</strong> un producto (al crearlo se copia todo):</p>
            <ul>
                <li><strong>Siempre</strong>: manda la maestra.</li>
                <li><strong>Solo si no se cambió aquí</strong>: si en esta tienda se modificó el campo desde la última sincronización, se respeta y aparece en «Protegidos».</li>
                <li><strong>Nunca</strong>: no se toca.</li>
            </ul>
            {if $sm_conn.id_mode == 'shared'}<div class="alert alert-warning">Conexión con ID compartido: lo normal es dejarlo todo en «Siempre».</div>{/if}
        {/if}
        {foreach from=$sm_groups item=g}
            <h4>{$g.label|escape:'html':'UTF-8'}</h4>
            <table class="table">
                <thead><tr>
                    <th style="width:40%">Campo</th>
                    {if $sm_role == 'master'}<th>Enviar</th><th>Regla de precio para esta tienda</th>{else}<th>Al actualizar</th>{/if}
                </tr></thead>
                <tbody>
                {foreach from=$g.rows item=r}
                    <tr>
                        <td>{$r.label|escape:'html':'UTF-8'}</td>
                        {if $sm_role == 'master'}
                            <td><input type="checkbox" name="field_{$r.field|escape:'html':'UTF-8'}" value="1"{if !empty($r.config.sync_enabled)} checked{/if}></td>
                            <td>
                                {if $r.pricing}
                                    <div class="form-inline">
                                        <select name="price_rule_{$r.field|escape:'html':'UTF-8'}" class="form-control">
                                            {foreach from=$sm_rules key=rk item=rl}
                                                <option value="{$rk|escape:'html':'UTF-8'}"{if $r.config.price_rule == $rk} selected{/if}>{$rl|escape:'html':'UTF-8'}</option>
                                            {/foreach}
                                        </select>
                                        <input type="text" class="form-control" style="width:90px" name="price_value_{$r.field|escape:'html':'UTF-8'}" value="{$r.config.price_value|floatval}">
                                    </div>
                                {/if}
                            </td>
                        {else}
                            <td>
                                {if $r.always}
                                    <span class="text-muted">Siempre (el stock lo manda la maestra)</span>
                                {else}
                                    <select name="policy_{$r.field|escape:'html':'UTF-8'}" class="form-control" style="max-width:320px">
                                        <option value="always"{if $r.config.overwrite_policy == 'always'} selected{/if}>Siempre</option>
                                        <option value="if_untouched"{if $r.config.overwrite_policy == 'if_untouched'} selected{/if}>Solo si no se cambió aquí</option>
                                        <option value="never"{if $r.config.overwrite_policy == 'never'} selected{/if}>Nunca</option>
                                    </select>
                                {/if}
                            </td>
                        {/if}
                    </tr>
                {/foreach}
                </tbody>
            </table>
        {/foreach}
        <div class="panel-footer">
            <button type="submit" name="submitSmFields" value="1" class="btn btn-default pull-right"><i class="process-icon-save"></i> Guardar</button>
        </div>
    </div>
</form>
