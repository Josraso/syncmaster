<div class="panel">
    <div class="panel-heading"><i class="icon-cloud-upload"></i> Carga inicial</div>
    <p>Envía el catálogo completo a una tienda hija por lotes, en este orden: {foreach from=$sm_phases item=p name=ph}{$p|escape:'html':'UTF-8'}{if !$smarty.foreach.ph.last} → {/if}{/foreach}.
       En esta tienda hay {$sm_counts.products|intval} productos, {$sm_counts.categories|intval} categorías y {$sm_counts.images|intval} imágenes.</p>
    <p>Puedes dejar esta página abierta para verla avanzar o cerrarla: el cron sigue con ella. Se puede pausar y continuar sin perder lo hecho.</p>
    {if $sm_connections}
        <form method="post" action="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=sync&amp;sm_action=start" class="form-inline">
            <select name="id_connection" class="form-control">
                {foreach from=$sm_connections item=c}
                    <option value="{$c.id_connection|intval}">{$c.name|escape:'html':'UTF-8'} ({if $c.id_mode == 'shared'}ID compartido{else}ID libre{/if})</option>
                {/foreach}
            </select>
            <div class="checkbox" style="margin:0 10px"><label><input type="checkbox" name="skip_images" value="1"> Sin imágenes</label></div>
            <button type="submit" class="btn btn-primary" data-sm-confirm="Se enviará el catálogo completo a la tienda elegida. ¿Empezar?"><i class="icon-play"></i> Empezar / continuar carga</button>
        </form>
    {else}
        <div class="alert alert-info">No hay tiendas hijas activas. Créalas en «Tiendas hijas».</div>
    {/if}
</div>

<div class="panel">
    <div class="panel-heading"><i class="icon-tasks"></i> Cargas <span class="badge">{$sm_jobs|@count}</span></div>
    {if $sm_jobs}
        <table class="table">
            <thead><tr><th>Tienda</th><th>Estado</th><th>Fase</th><th style="width:25%">Progreso</th><th>Hechos / con error</th><th>Fechas</th><th class="text-right">Acciones</th></tr></thead>
            <tbody>
            {foreach from=$sm_jobs item=j}
                <tr data-sm-job="{$j.id_job|intval}" data-sm-job-status="{$j.status|escape:'html':'UTF-8'}">
                    <td>{$j.connection_name|escape:'html':'UTF-8'}</td>
                    <td><span class="label {if $j.status == 'done'}label-success{elseif $j.status == 'running' || $j.status == 'pending'}label-info{elseif $j.status == 'paused'}label-warning{else}label-danger{/if}" data-sm-job-statuslabel>{$j.status_label|escape:'html':'UTF-8'}</span></td>
                    <td data-sm-job-phase>{$j.phase_label|escape:'html':'UTF-8'}</td>
                    <td>
                        <div class="progress" style="margin:0">
                            <div class="progress-bar{if $j.status == 'running'} progress-bar-striped active{/if}" role="progressbar" style="width:{$j.progress_pct|intval}%" data-sm-job-bar>{$j.progress_pct|intval}%</div>
                        </div>
                    </td>
                    <td><span data-sm-job-processed>{$j.processed_items|intval}</span> / <span data-sm-job-failed>{$j.failed_items|intval}</span></td>
                    <td><small>{$j.date_fmt|escape:'html':'UTF-8'}{if $j.done_fmt}<br>fin: {$j.done_fmt|escape:'html':'UTF-8'}{/if}</small></td>
                    <td class="text-right">
                        <div class="btn-group">
                            {if $j.status == 'running' || $j.status == 'pending'}
                                <a class="btn btn-default btn-sm" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=sync&amp;sm_action=pause&amp;id_job={$j.id_job|intval}"><i class="icon-pause"></i> Pausar</a>
                            {elseif $j.status == 'paused'}
                                <a class="btn btn-default btn-sm" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=sync&amp;sm_action=resume&amp;id_job={$j.id_job|intval}"><i class="icon-play"></i> Continuar</a>
                            {/if}
                            {if $j.status != 'done' && $j.status != 'failed'}
                                <a class="btn btn-default btn-sm" href="{$sm_base|escape:'html':'UTF-8'}&amp;sm_section=sync&amp;sm_action=cancel&amp;id_job={$j.id_job|intval}" data-sm-confirm="¿Cancelar esta carga? Lo ya enviado se queda en la hija."><i class="icon-remove"></i> Cancelar</a>
                            {/if}
                        </div>
                    </td>
                </tr>
                {if $j.error_log}
                    <tr><td colspan="7"><div class="alert alert-warning" style="margin:0" data-sm-job-error="{$j.id_job|intval}">{$j.error_log|escape:'html':'UTF-8'|nl2br}</div></td></tr>
                {/if}
            {/foreach}
            </tbody>
        </table>
        <div class="alert alert-info" data-sm-live style="display:none"></div>
    {else}
        <p class="text-muted">Todavía no se ha hecho ninguna carga.</p>
    {/if}
</div>
