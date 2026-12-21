{if $sm_role == 'master'}
    <div class="panel">
        <div class="panel-heading"><i class="icon-key"></i> Código de conexión para «{$sm_conn.name|escape:'html':'UTF-8'}»</div>
        <p>En la tienda hija: instala SyncMaster, elige <strong>Hija</strong> y pega este código en <em>Conexión con la maestra</em>. Lleva la dirección de esta tienda, las claves y el modo de ID.</p>
        <div class="input-group">
            <input type="text" class="form-control" readonly id="sm-conn-code" value="{$sm_code|escape:'html':'UTF-8'}">
            <span class="input-group-btn"><button type="button" class="btn btn-default" data-sm-copy="sm-conn-code"><i class="icon-copy"></i> Copiar</button></span>
        </div>
        <p class="help-block">Si cambias el modo de ID, vuelve a pegar el código en la hija. Las claves no cambian.</p>
        {if $sm_conn.id_mode == 'shared'}
            <div class="alert alert-warning">ID compartido: la hija es una réplica. Cualquier producto de la hija con el mismo ID que uno de esta tienda se sobrescribe sin avisar.</div>
        {/if}
    </div>
{else}
    <div class="panel">
        <div class="panel-heading"><i class="icon-info-circle"></i> Datos de la conexión</div>
        <table class="table">
            <tr><td>Maestra</td><td>{$sm_conn.remote_url|escape:'html':'UTF-8'}</td></tr>
            <tr><td>Modo de ID</td><td>{if $sm_conn.id_mode == 'shared'}Compartido: la maestra sobrescribe los mismos ID sin avisar{else}Libre: se respetan los cambios de esta tienda según «Campos»{/if}</td></tr>
        </table>
        <p>Siguientes pasos: revisa <a href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=tax&amp;id_connection={$sm_conn.id_connection|intval}">IVA y precio</a>,
            <a href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=langs&amp;id_connection={$sm_conn.id_connection|intval}">Idiomas</a> y
            <a href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=fields&amp;id_connection={$sm_conn.id_connection|intval}">Campos</a>.</p>
    </div>
{/if}
