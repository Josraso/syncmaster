{include file=$sm_tpl_dir|cat:'conn_picker.tpl'}
<form method="post" action="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=langs&amp;id_connection={$sm_conn.id_connection|intval}">
    <div class="panel">
        <div class="panel-heading">
            <i class="icon-flag"></i> Idiomas — {$sm_conn.name|escape:'html':'UTF-8'}
            <span class="panel-heading-action">
                <a class="list-toolbar-btn" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=langs&amp;refresh=1&amp;id_connection={$sm_conn.id_connection|intval}" title="Volver a leer la maestra"><i class="process-icon-refresh"></i></a>
            </span>
        </div>
        <p>Para cada idioma de esta tienda, de qué idioma de la maestra se copian nombres, descripciones, URLs, etiquetas, características y atributos.
           «No tocar» deja ese idioma como esté (al crear un producto nuevo se rellena con el idioma por defecto para que no quede vacío).</p>
        <table class="table">
            <thead><tr><th>Idioma de esta tienda</th><th>Se copia del idioma de la maestra</th></tr></thead>
            <tbody>
            {foreach from=$sm_rows item=r}
                <tr>
                    <td>{$r.lang.name|escape:'html':'UTF-8'} <small class="text-muted">({$r.lang.iso_code|escape:'html':'UTF-8'})</small>{if $r.lang.id_lang == $sm_default_lang} <span class="label label-info">por defecto</span>{/if}</td>
                    <td>
                        <select name="lang_map[{$r.lang.id_lang|intval}]" class="form-control" style="max-width:320px">
                            <option value="">— No tocar —</option>
                            {foreach from=$sm_master_langs item=ml}
                                <option value="{$ml.iso|escape:'html':'UTF-8'}"{if $r.selected == $ml.iso} selected{/if}>{$ml.name|escape:'html':'UTF-8'} ({$ml.iso|escape:'html':'UTF-8'})</option>
                            {/foreach}
                        </select>
                    </td>
                </tr>
            {/foreach}
            </tbody>
        </table>
        {if !$sm_master_langs}<div class="alert alert-warning">No se han podido leer los idiomas de la maestra: pulsa actualizar cuando responda.</div>{/if}
        <div class="panel-footer">
            <button type="submit" name="submitSmLangs" value="1" class="btn btn-default pull-right"><i class="process-icon-save"></i> Guardar</button>
        </div>
    </div>
</form>
