<tr>
	<td width="50%"{% if sqlite_legacy|default(false) %} class="contentEntry1"{% endif %}>{{ lang['dbtype'] }}</td>
	<td width="50%"{% if sqlite_legacy|default(false) %} class="contentEntry2"{% endif %}>
		SQLite
		<input type="hidden" name="save_con[dbtype]" id="db_dbtype" value="sqlite"/>
		<input type="hidden" name="save_con[dbhost]" value="{{ config['dbhost']|default('')|e('html_attr') }}"/>
		<input type="hidden" name="save_con[dbname]" value="{{ config['dbname']|default('')|e('html_attr') }}"/>
		<input type="hidden" name="save_con[dbuser]" value="{{ config['dbuser']|default('')|e('html_attr') }}"/>
		<input type="hidden" name="save_con[dbpasswd]" value="{{ config['dbpasswd']|default('')|e('html_attr') }}"/>
	</td>
</tr>
<tr>
	<td width="50%"{% if sqlite_legacy|default(false) %} class="contentEntry1"{% endif %}>
		{{ lang['dbpath'] }}
		{% if sqlite_help_block|default(false) %}
			<span class="help-block">{{ lang['dbpath_readonly'] }}</span>
		{% else %}
			{% if sqlite_legacy|default(false) %}<br/>{% endif %}
			<small{% if not sqlite_legacy|default(false) %} class="form-text text-muted"{% endif %}>{{ lang['dbpath_readonly'] }}</small>
		{% endif %}
	</td>
	<td width="50%"{% if sqlite_legacy|default(false) %} class="contentEntry2" valign="middle"{% endif %}><input id="db_dbpath" type="text" name="save_con[dbpath]" value="{{ config['dbpath']|default(config['dbname']|default(''))|e('html_attr') }}" class="{% if sqlite_legacy|default(false) %}important{% else %}form-control{% endif %}" readonly/></td>
</tr>
