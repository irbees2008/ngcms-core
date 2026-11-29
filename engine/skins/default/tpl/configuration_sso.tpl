{% if canManageSSO %}
<tr>
	<td colspan="2"><strong>{{ lang['sso_title'] }}</strong></td>
</tr>
<tr>
	<td width="50%">{{ lang['sso_enabled'] }}<br><small>{{ lang['sso_enabled_desc'] }}</small></td>
	<td>{{ mkSelectNY({'name': 'save_con[sso_enabled]', 'value': config['sso_enabled']|default('0')}) }}</td>
</tr>
<tr>
	<td>{{ lang['sso_auto'] }}<br><small>{{ lang['sso_auto_desc'] }}</small></td>
	<td>{{ mkSelectNY({'name': 'save_con[sso_auto]', 'value': config['sso_auto']|default('0')}) }}</td>
</tr>
<tr>
	<td>{{ lang['sso_domains'] }}<br><small>{{ lang['sso_domains_desc'] }}</small></td>
	<td><textarea cols="45" rows="4" name="save_con[sso_domains]" class="form-control">{{ config['sso_domains']|default('')|e }}</textarea></td>
</tr>
{% endif %}
