<div class="guard-protection">
    <h3>{$guard.text.title|escape:'html'}</h3>
    <div class="row">
        {if $guard.ip}
            <div class="col-sm-6">
                <strong>{$guard.text.ip|escape:'html'}</strong>
                <div>{$guard.ip|escape:'html'}</div>
            </div>
        {/if}
        <div class="col-sm-6">
            <strong>{$guard.text.state|escape:'html'}</strong>
            <div>
                <span class="label {if $guard.status eq 'protected'}label-success{elseif $guard.status eq 'attack' or $guard.status eq 'limited' or $guard.status eq 'pending'}label-warning{elseif $guard.status eq 'suspended'}label-danger{else}label-default{/if}">{$guard.statusLabel|escape:'html'}</span>
            </div>
        </div>
    </div>
    {if $guard.detail}
        <p class="text-muted">{$guard.detail|escape:'html'}</p>
    {/if}
    {if $guard.frameUrl}
        <iframe src="{$guard.frameUrl|escape:'html'}" title="{$guard.text.frameTitle|escape:'html'}" referrerpolicy="no-referrer" loading="lazy" style="width:100%;min-height:640px;border:0;"></iframe>
        <p><a href="{$guard.frameUrl|escape:'html'}" target="_blank" rel="noopener noreferrer">{$guard.text.open|escape:'html'}</a></p>
    {elseif $guard.status eq 'unavailable'}
        <p>{$guard.text.unavailable|escape:'html'}</p>
    {/if}
</div>
