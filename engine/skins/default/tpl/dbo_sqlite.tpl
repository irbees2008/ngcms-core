{% if admin_skin not in ['default', 'default4', 'default6', 'gray', 'my', 'old', 'old2', 'olds', 'oniks', 'velonik'] %}
	{% set admin_skin = 'default' %}
{% endif %}
{% set legacy = admin_skin in ['default6', 'old', 'old2', 'olds'] %}
{% set panel = admin_skin in ['my', 'oniks'] %}
{% if admin_skin == 'default4' %}
	<div class="content-header"><div class="container-fluid">
{% elseif admin_skin in ['default', 'gray'] %}
	<div class="container-fluid">
{% endif %}
{% if admin_skin in ['default', 'default4', 'gray', 'old2'] %}
	{% if admin_skin == 'old2' %}<div class="comments-area" style="margin-bottom: 30px;">{% endif %}
	<div class="row mb-2">
		<div class="col-sm-6 d-none d-md-block">
			{% if admin_skin == 'old2' %}<h3>{{ lang.dbo.title }}</h3>{% else %}<h1 class="m-0 text-dark">{{ lang.dbo.title }}</h1>{% endif %}
		</div>
		<div class="col-sm-6">
			<ol class="breadcrumb float-sm-right">
				<li class="breadcrumb-item"><a href="{{ php_self }}"><i class="fa fa-home"></i></a></li>
				<li class="breadcrumb-item active" aria-current="page">{{ lang.dbo.title }}</li>
			</ol>
		</div>
	</div>
	{% if admin_skin == 'old2' %}</div>{% endif %}
{% elseif admin_skin == 'velonik' %}
	<div class="row mb-2"><div class="col-12">
		<ol class="breadcrumb m-0">
			<li class="breadcrumb-item"><a href="{{ php_self }}"><i class="fa fa-home"></i></a></li>
			<li class="breadcrumb-item active">{{ lang.dbo.title }}</li>
		</ol>
		<h4>{{ lang.dbo.title }}</h4>
	</div></div>
{% elseif admin_skin == 'my' %}
	<div class="row breadcrumb"><ol class="breadcrumb-entry">
		<li><a href="{{ php_self }}"><i class="fa fa-home"></i></a></li>
		<li class="active"><a href="{{ php_self }}?mod=dbo">{{ lang.dbo.title }}</a></li>
	</ol></div>
{% elseif admin_skin == 'oniks' %}
	<ul class="breadcrumb">
		<li><a href="{{ php_self }}"><i class="fa fa-home"></i></a></li>
		<li class="active">{{ lang.dbo.title }}</li>
	</ul>
{% endif %}
{% if admin_skin == 'default4' %}
	</div></div><section class="content"><div class="container-fluid">
{% elseif admin_skin in ['default', 'gray'] %}
	</div>
{% elseif admin_skin == 'oniks' %}
	<div class="page-main">
{% elseif admin_skin == 'my' %}
	<div class="row"><div class="col-md-12">
{% elseif admin_skin in ['old2', 'olds'] %}
	<div class="comments-area">
{% endif %}
{% if admin_skin in ['default6', 'old', 'olds'] %}
	<table border="0" width="100%" cellpadding="0" cellspacing="0"><tr>
		<td class="contentHead">
			{% if admin_skin != 'olds' %}<img src="{{ skins_url }}/images/nav.gif" hspace="8" alt=""/>{% endif %}
			<a href="{{ php_self }}?mod=dbo">{{ lang.dbo.title }}</a>
		</td>
	</tr></table>
{% endif %}
{% if legacy %}
	<table class="content" border="0" cellspacing="0" cellpadding="0" width="100%"><tr><td class="contentEntry1">
{% elseif admin_skin == 'velonik' %}
	<div class="x_panel"><div class="x_content">
{% elseif panel %}
	<div class="panel panel-default"><div class="panel-body">
{% else %}
	<div class="card mb-4"><div class="card-body">
{% endif %}
		<p>{{ lang.dbo.sqlite_check_desc }}</p>
		<form class="mb-3" method="post" action="{{ php_self }}?mod=dbo">
			<input type="hidden" name="token" value="{{ token }}"/>
			<input type="hidden" name="subaction" value="modify"/>
			<button type="submit" class="{% if legacy %}button{% elseif panel %}btn btn-default{% else %}btn btn-outline-dark{% endif %}" name="sqlite_check" value="1">{{ lang.dbo.sqlite_check }}</button>
		</form>
		<p>{{ lang.dbo.sqlite_maintenance_notice }}</p>
		<p>{{ lang.dbo.sqlite_vacuum_warning }}</p>
		<form class="mb-3" method="post" action="{{ php_self }}?mod=dbo">
			<input type="hidden" name="token" value="{{ token }}"/>
			<input type="hidden" name="subaction" value="modify"/>
			<div class="form-group">
				<label><input type="checkbox" name="sqlite_vacuum_confirm" value="1" required/> {{ lang.dbo.sqlite_vacuum_confirm }}</label>
			</div>
			<button type="submit" class="{% if legacy %}button{% elseif panel %}btn btn-default{% else %}btn btn-outline-dark{% endif %}" name="sqlite_vacuum" value="1">{{ lang.dbo.sqlite_vacuum }}</button>
		</form>
{% if legacy %}
	</td></tr></table>
	<table class="content" border="0" cellspacing="0" cellpadding="0" width="100%"><tr><td class="contentEntry1">
{% elseif admin_skin == 'velonik' %}
	</div></div><div class="x_panel"><div class="x_content">
{% elseif panel %}
	</div></div><div class="panel panel-default"><div class="panel-body">
{% else %}
	</div></div><div class="card"><div class="card-body">
{% endif %}
		<p>{{ lang.dbo.sqlite_backup_notice }}</p>
		<form class="mt-3" method="post" action="{{ php_self }}?mod=dbo">
			<input type="hidden" name="token" value="{{ token }}"/>
			<input type="hidden" name="subaction" value="modify"/>
			<button type="submit" class="{% if legacy %}button{% elseif panel %}btn btn-default{% else %}btn btn-outline-success{% endif %}" name="sqlite_backup" value="1">{{ lang.dbo.sqlite_backup }}</button>
		</form>
		{% if sqlite_backups %}
			<form method="post" action="{{ php_self }}?mod=dbo">
				<input type="hidden" name="token" value="{{ token }}"/>
				<input type="hidden" name="subaction" value="modify"/>
				<div class="form-group">
					<label for="sqlite_backup_name">{{ lang.dbo.sqlite_backup_select }}</label>
					<select id="sqlite_backup_name" name="sqlite_backup_name"{% if not legacy %} class="form-control"{% endif %}>
						{% for name in sqlite_backups %}
							<option value="{{ name|e('html_attr') }}">{{ name|e }}</option>
						{% endfor %}
					</select>
				</div>
				<p>{{ lang.dbo.sqlite_restore_warning }}</p>
				<div class="form-group">
					<label><input type="checkbox" name="sqlite_restore_confirm" value="1" required/> {{ lang.dbo.sqlite_restore_confirm }}</label>
				</div>
				<button type="submit" class="{% if legacy %}button{% elseif panel %}btn btn-warning{% else %}btn btn-outline-warning{% endif %}" name="sqlite_restore" value="1">{{ lang.dbo.sqlite_restore }}</button>
			</form>
		{% endif %}
{% if legacy %}
	</td></tr></table>
{% else %}
	</div></div>
{% endif %}
{% if admin_skin == 'default4' %}
	</div></section>
{% elseif admin_skin == 'my' %}
	</div></div>
{% elseif admin_skin in ['oniks', 'old2', 'olds'] %}
	</div>
{% endif %}
