{% if config['dbtype']|default('pdo') == 'sqlite' %}
<tr>
	<td width="50%"{% if retention_legacy|default(false) %} class="contentEntry1"{% endif %}>
		{{ lang['sqlite_backup_retention'] }}<br/><small>{{ lang['sqlite_backup_retention_desc'] }}</small>
	</td>
	<td width="50%"{% if retention_legacy|default(false) %} class="contentEntry2"{% endif %}>
		<select name="save_con[sqlite_backup_retention]"{% if not retention_legacy|default(false) %} class="form-control"{% endif %}>
			{% for period in ['never', 'week', 'month', 'halfyear', 'year'] %}
				<option value="{{ period }}"{% if config['sqlite_backup_retention']|default('never') == period %} selected{% endif %}>{{ lang['sqlite_backup_retention_' ~ period] }}</option>
			{% endfor %}
		</select>
	</td>
</tr>
{% endif %}
