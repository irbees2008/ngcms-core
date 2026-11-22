<table class="table">
	<tr>
		<td>
			<label for="sqlite_auto_backup">{{ lang['auto_backup'] }}</label>
			<select id="sqlite_auto_backup" name="save_con[auto_backup]">
				<option value="1"{% if config['auto_backup']|default('0') != '0' %} selected{% endif %}>{{ lang['yesa'] }}</option>
				<option value="0"{% if config['auto_backup']|default('0') == '0' %} selected{% endif %}>{{ lang['noa'] }}</option>
			</select>
			<br/><label for="sqlite_auto_backup_time">{{ lang['auto_backup_time'] }}</label>
			<input id="sqlite_auto_backup_time" type="number" min="1" name="save_con[auto_backup_time]" value="{{ config['auto_backup_time']|default('48')|e('html_attr') }}" required/>
		</td>
	</tr>
</table>
