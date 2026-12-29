<?php
/**
 * Homelab, vault bulk, Strava, and local agents are explicit.
 * health:read is included in Read and write and Read only.
 */
?>
<fieldset class="homelab-scopes">
    <legend class="text-sm text-primary mb-1">Homelab</legend>
    <p class="text-muted text-xs">Not included in Read and write or Read only. Each app is granted on its own. Write includes read for that app.</p>
    <div class="homelab-scope-grid">
        <?php foreach (\Dashboard\Api\V1\Scope::HOMELAB as $homelabArea): ?>
        <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" name="homelab_scope" value="<?= e($homelabArea) ?>:read"> <span class="mono"><?= e($homelabArea) ?>:read</span></label>
        <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" name="homelab_scope" value="<?= e($homelabArea) ?>:write"> <span class="mono"><?= e($homelabArea) ?>:write</span></label>
        <?php endforeach; ?>
    </div>
</fieldset>
<fieldset class="homelab-scopes">
    <legend class="text-sm text-primary mb-1">Vault bulk edit</legend>
    <p class="text-muted text-xs">Not included in Read and write, Read only, or pages:write. One page or one folder still uses pages:write.</p>
    <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" name="pages_bulk" value="1"> <span class="mono">pages:bulk</span> — find and replace across the whole vault</label>
</fieldset>
<fieldset class="homelab-scopes">
    <legend class="text-sm text-primary mb-1">Health, fitness, Strava, location, and rules</legend>
    <p class="text-muted text-xs">health:read is included in Read and write and Read only. fitness:read is included the same way. health:write, fitness:write, strava:read, and strava:write are granted explicitly. So are location and automations, for read and for write. phone is what the phone app needs. A rule that runs a salvo, controls Home Assistant, or adds a todo needs that scope too. Write includes read for that same area.</p>
    <div class="homelab-scope-grid">
        <?php foreach (\Dashboard\Api\V1\Scope::GUARDED as $guardedArea): ?>
        <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" name="guarded_scope" value="<?= e($guardedArea) ?>:read"> <span class="mono"><?= e($guardedArea) ?>:read</span></label>
        <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" name="guarded_scope" value="<?= e($guardedArea) ?>:write"> <span class="mono"><?= e($guardedArea) ?>:write</span></label>
        <?php endforeach; ?>
    </div>
</fieldset>
<fieldset class="homelab-scopes">
    <legend class="text-sm text-primary mb-1">Local agents, MCP filesystem, repos, and Home Assistant</legend>
    <p class="text-muted text-xs">Not included in Read and write or Read only. <span class="mono">agents:write</span> includes <span class="mono">agents:read</span> and covers OpenCode, Hermes, and OpenClaw. <span class="mono">fs:write</span> includes <span class="mono">fs:read</span> and covers the allowlisted MCP filesystem. <span class="mono">repos:write</span> includes <span class="mono">repos:read</span> and covers GitHub repositories under /srv/dev/sandbox. <span class="mono">homeassistant:write</span> includes <span class="mono">homeassistant:read</span> and can do anything Home Assistant can, unlocking a door included. Only an admin can grant the repos and homeassistant scopes.</p>
    <div class="homelab-scope-grid">
        <?php foreach (\Dashboard\Api\V1\Scope::PRIVILEGED as $privilegedArea): ?>
        <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" name="privileged_scope" value="<?= e($privilegedArea) ?>:read"> <span class="mono"><?= e($privilegedArea) ?>:read</span></label>
        <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" name="privileged_scope" value="<?= e($privilegedArea) ?>:write"> <span class="mono"><?= e($privilegedArea) ?>:write</span></label>
        <?php endforeach; ?>
    </div>
</fieldset>
