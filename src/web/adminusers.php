<?
 // ------------------------------------------------------------------------------
 // NiDB adminusers.php
 // Copyright (C) 2004 - 2026
 // Gregory A Book <gregory.book@hhchealth.org> <gbook@gbook.org>
 // Olin Neuropsychiatry Research Center, Hartford Hospital
 // ------------------------------------------------------------------------------
 // GPLv3 License:

 // This program is free software: you can redistribute it and/or modify
 // it under the terms of the GNU General Public License as published by
 // the Free Software Foundation, either version 3 of the License, or
 // (at your option) any later version.

 // This program is distributed in the hope that it will be useful,
 // but WITHOUT ANY WARRANTY; without even the implied warranty of
 // MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 // GNU General Public License for more details.

 // You should have received a copy of the GNU General Public License
 // along with this program.  If not, see <http://www.gnu.org/licenses/>.
 // ------------------------------------------------------------------------------

	define("LEGIT_REQUEST", true);
	
	session_start();
	ob_start(); /* buffer output so POST/Redirect/GET (a header('Location') redirect) works despite the HTML rendered below */
?>

<html>
	<head>
		<link rel="icon" type="image/png" href="images/squirrel.png">
		<title>NiDB - Manage Users</title>
	</head>

<body>
	<div id="wrapper">
<?
	require "functions.php";
	require "includes_php.php";
	require "includes_html.php";
	require "menu.php";

	//PrintVariable($_POST,'post');
	if (!isAdmin()) {
		Error("This account does not have permissions to view this page");
	}
	else {
		/* ----- setup variables ----- */
		/* mutating actions require a POST with this session's CSRF token (N89) */
		$action = GetSafeAction(array('add', 'update', 'delete', 'enable', 'disable', 'resetpassword', 'approvesignup', 'rejectsignup'));
		$id = (int)GetVariable("id");
		$pendingid = (int)GetVariable("pendingid");
		$approveinstanceid = (int)GetVariable("approveinstanceid");
		$username = GetVariable("username");
		$password = GetVariable("password");
		$fullname = GetVariable("fullname");
		$email = GetVariable("email");
		$enabled = GetVariable("enabled");
		$isadmin = GetVariable("isadmin");
		$userperms = GetVariable("userperms");
		if (!is_array($userperms)) $userperms = array();
		$instanceid = GetVariable("instanceid");
		if (!is_array($instanceid)) $instanceid = array();
		$projectadmin = GetVariable("projectadmin");
		if (!is_array($projectadmin)) $projectadmin = array();
		$modifydata = GetVariable("modifydata");
		if (!is_array($modifydata)) $modifydata = array();
		$viewdata = GetVariable("viewdata");
		if (!is_array($viewdata)) $viewdata = array();
		$modifyphi = GetVariable("modifyphi");
		if (!is_array($modifyphi)) $modifyphi = array();
		$viewphi = GetVariable("viewphi");
		if (!is_array($viewphi)) $viewphi = array();
		
		/* only a site admin can change a site-admin account; admins may manage other admins (N90, decision 2026-11-25) */
		if (in_array($action, array('update', 'delete', 'enable', 'disable', 'resetpassword', 'editform')) && !CanManageUser($id)) {
			ob_start();
			Error("Only a site admin can view or change a site admin account");
			$_SESSION['flash'] = ob_get_clean();
			RedirectTo("adminusers.php");
		}

		/* determine action */
		switch ($action) {
			case 'editform':
				DisplayUserForm("edit", $id);
				break;
			case 'addform':
				DisplayUserForm("add", "");
				break;
			/* mutating actions use POST/Redirect/GET: run the handler, stash its message,
			   then redirect to a GET so a refresh/Back doesn't re-submit the form */
			case 'enable':
				ob_start();
				EnableUser($id);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("adminusers.php");
				break;
			case 'disable':
				ob_start();
				DisableUser($id);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("adminusers.php");
				break;
			case 'update':
				ob_start();
				UpdateUser($id, $username, $password, $fullname, $email, $enabled, $isadmin, $userperms, $instanceid, $projectadmin, $modifydata, $viewdata, $modifyphi, $viewphi);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("adminusers.php");
				break;
			case 'add':
				ob_start();
				AddUser($username, $password, $fullname, $email, $enabled, $isadmin, $userperms, $instanceid);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("adminusers.php");
				break;
			case 'resetpassword':
				ob_start();
				ResetUserPassword($id);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("adminusers.php");
				break;
			case 'delete':
				ob_start();
				DeleteUser($id);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("adminusers.php");
				break;
			case 'approvesignup':
				ob_start();
				ApproveSignup($pendingid, $approveinstanceid);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("adminusers.php");
				break;
			case 'rejectsignup':
				ob_start();
				RejectSignup($pendingid);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("adminusers.php");
				break;
			default:
				DisplayUserList();
		}
	}	
	
	/* ------------------------------------ functions ------------------------------------ */


	/* -------------------------------------------- */
	/* ------- NormalizeUserPermissions ----------- */
	/* -------------------------------------------- */
	/* the user permissions to save, from the posted checkbox values. Applies the same rules as the
	   form's script, so they hold even if the script is bypassed: unknown values are dropped; a
	   disabled account has no user permissions and is not an admin; Downloads ONLY excludes every
	   other user permission and admin. $isadmin is cleared in place when a rule removes it */
	function NormalizeUserPermissions($enabled, &$isadmin, $perms) {
		$valid = array_keys(UserPermissionLabels());
		$perms = array_values(array_intersect($valid, (array)$perms));
		if (!$enabled) {
			$isadmin = 0;
			return array();
		}
		if (in_array('DOWNLOADS_ONLY', $perms, true)) {
			$isadmin = 0;
			return array('DOWNLOADS_ONLY');
		}
		return $perms;
	}


	/* -------------------------------------------- */
	/* ------- GetUserPermissionsFromRow ---------- */
	/* -------------------------------------------- */
	/* users.user_permissions (a comma-separated set, or NULL) as an array */
	function GetUserPermissionsFromRow($row) {
		$value = trim((string)($row['user_permissions'] ?? ''));
		return ($value == '') ? array() : explode(',', $value);
	}


	/* -------------------------------------------- */
	/* ------- SyncApiKey ------------------------- */
	/* -------------------------------------------- */
	/* API_ACCESS in user_permissions is the permission; api_users only holds the key. Creates a key
	   (shown once) when API_ACCESS is granted and there is none, and deletes the key when API_ACCESS is
	   removed. Admins and site admins have API access without the flag (decision 2026-12-16), so an
	   admin's existing key is kept; an admin without the flag can create one in My Account */
	function SyncApiKey($username, $hasflag, $isadmin) {
		$sqlstring = "select apiuser_id from api_users where username = ? limit 1";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $username);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username]);
		mysqli_stmt_close($stmt);
		$hasapiuser = (mysqli_num_rows($result) > 0);

		if ($hasflag && !$hasapiuser) {
			$apikey = bin2hex(random_bytes(32));
			$algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : (defined('PASSWORD_ARGON2I') ? PASSWORD_ARGON2I : PASSWORD_BCRYPT);
			$hash = password_hash($apikey, $algo);
			$sqlstring = "insert into api_users (username, credential) values (?, ?)";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'ss', $username, $hash);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username, '[hash]']);
			mysqli_stmt_close($stmt);
			Notice("API access enabled for " . htmlspecialchars($username) . ". API key (save this — it will not be shown again): <tt>$apikey</tt>");
		}
		elseif (!$hasflag && !$isadmin && $hasapiuser) {
			$sqlstring = "delete from api_users where username = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 's', $username);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username]);
			mysqli_stmt_close($stmt);
		}
	}


	/* -------------------------------------------- */
	/* ------- UpdateUser ------------------------- */
	/* -------------------------------------------- */
	function UpdateUser($id, $username, $password, $fullname, $email, $enabled, $isadmin, $userperms, $instanceid, $projectadmin, $modifydata, $viewdata, $modifyphi, $viewphi) {
		$id = (int)$id;
		$isadmin = GetMySQLTinyInt($isadmin);
		$enabled = GetMySQLTinyInt($enabled);
		$userperms = NormalizeUserPermissions($enabled, $isadmin, $userperms);
		$userpermsvalue = (count($userperms) > 0) ? implode(',', $userperms) : null;

		/* a renamed account must have a valid username (N51). An unchanged existing name is not re-checked */
		$sqlstring = "select username from users where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		$row = ($result) ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		mysqli_stmt_close($stmt);
		if ((($row['username'] ?? null) !== $username) && (!IsValidUsername($username))) {
			Error("Username can only contain letters, numbers, and the characters . _ @ + - (maximum 45 characters). The user was not updated.");
			return;
		}

		/* start a transaction */
		$result = MySQLiQuery("start transaction", __FILE__, __LINE__);

		/* determine their current login type */
		$sqlstring = "select login_type from users where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		$logintype = (($row['login_type'] ?? '') == "Standard") ? "Standard" : "NIS";

		/* update the user (only touch the password when a new one was entered) */
		if ($password != "") {
			$sqlstring = "update users set username = ?, password = sha1(?), user_fullname = ?, user_email = ?, user_enabled = ?, user_isadmin = ?, user_permissions = ?, login_type = ? where user_id = ?";
			$params = [$username, $password, $fullname, $email, $enabled, $isadmin, $userpermsvalue, $logintype, $id];
			$types = 'ssssiissi';
		}
		else {
			$sqlstring = "update users set username = ?, user_fullname = ?, user_email = ?, user_enabled = ?, user_isadmin = ?, user_permissions = ?, login_type = ? where user_id = ?";
			$params = [$username, $fullname, $email, $enabled, $isadmin, $userpermsvalue, $logintype, $id];
			$types = 'sssiissi';
		}
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, $types, ...$params);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);
		if ($password != "")
			RefreshPasswordStamp($id); /* if this is your own account, stay logged in here (N92) */

		/* delete all previous rows from the user_instance table for this user */
		$sqlstring = "delete from user_instance where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);
		/* and then insert the new user_instance rows */
		foreach ($instanceid as $instid) {
			$instid = (int)$instid;
			$sqlstring = "insert into user_instance (user_id, instance_id, isdefaultinstance, instance_joinrequest) values (?, ?, 0, 0)";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'ii', $id, $instid);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id, $instid]);
			mysqli_stmt_close($stmt);
		}
		
		/* The user_project rows for this user are about to be deleted and rebuilt from the
		   permission checkboxes below. That table also holds columns that are NOT part of this
		   form - the user's project favorites and their last-viewed date - so remember them here
		   and restore them after the rebuild, otherwise editing a user's permissions silently
		   clears their favorites. */
		$preserveduserproject = array();
		$sqlstring = "select project_id, favorite, lastview_cleardate from user_project where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		if ($result) {
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				/* only worth restoring if there is something non-default to restore */
				if ((($row['favorite'] ?? 0) == 0) && (is_null($row['lastview_cleardate'])))
					continue;
				$preserveduserproject[(int)$row['project_id']] = array(
					'favorite' => (int)($row['favorite'] ?? 0),
					'lastview_cleardate' => $row['lastview_cleardate']
				);
			}
		}
		mysqli_stmt_close($stmt);

		/* delete all previous rows from the user_project table for this user */
		$sqlstring = "delete from user_project where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);

		/* Edit permission implies View permission */
		$viewdata = array_unique(array_merge($viewdata, $modifydata));
		$viewphi = array_unique(array_merge($viewphi, $modifyphi));

		/* rebuild the permission rows from the checkbox lists (SetUserProjectFlag whitelists the column) */
		foreach ($projectadmin as $projectid) SetUserProjectFlag($id, $projectid, 'project_admin');
		foreach ($modifydata as $projectid)   SetUserProjectFlag($id, $projectid, 'write_data');
		foreach ($viewdata as $projectid)     SetUserProjectFlag($id, $projectid, 'view_data');
		foreach ($modifyphi as $projectid)    SetUserProjectFlag($id, $projectid, 'write_phi');
		foreach ($viewphi as $projectid)      SetUserProjectFlag($id, $projectid, 'view_phi');

		/* Restore the favorites and last-viewed dates saved before the rebuild above. The update
		   only touches rows the rebuild re-created, so a project the user no longer has any
		   permission on stays absent - the row lifecycle is unchanged, only the lost columns are
		   put back. */
		foreach ($preserveduserproject as $preservedprojectid => $preservedvalues) {
			/* lastview_cleardate is only written back when it had a value. A NULL there is already
			   the column default, so leaving it alone is equivalent and avoids binding a NULL into
			   a datetime column */
			if (is_null($preservedvalues['lastview_cleardate'])) {
				$sqlstring = "update user_project set favorite = ? where user_id = ? and project_id = ?";
				$params = array($preservedvalues['favorite'], $id, $preservedprojectid);
				$types = 'iii';
			}
			else {
				$sqlstring = "update user_project set favorite = ?, lastview_cleardate = ? where user_id = ? and project_id = ?";
				$params = array($preservedvalues['favorite'], $preservedvalues['lastview_cleardate'], $id, $preservedprojectid);
				$types = 'isii';
			}
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, $types, ...$params);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
			mysqli_stmt_close($stmt);
		}

		/* API key follows the API_ACCESS permission */
		SyncApiKey($username, in_array('API_ACCESS', $userperms, true), ($isadmin || IsSiteAdminAccount($id)));

		/* commit transaction */
		$result = MySQLiQuery("commit", __FILE__, __LINE__);

		Notice(htmlspecialchars($username) . " updated");
	}


	/* -------------------------------------------- */
	/* ------- SetUserProjectFlag ----------------- */
	/* -------------------------------------------- */
	/* Ensure a user_project row exists for ($id, $projectid) and set one permission flag to 1.
	   $column is whitelisted (it becomes a column identifier, which can't be bound). */
	function SetUserProjectFlag($id, $projectid, $column) {
		$valid = array('project_admin', 'write_data', 'view_data', 'write_phi', 'view_phi');
		if (!in_array($column, $valid, true)) return;
		$id = (int)$id;
		$projectid = (int)$projectid;

		$sqlstring = "select userproject_id from user_project where user_id = ? and project_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', $id, $projectid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id, $projectid]);
		$exists = (mysqli_num_rows($result) > 0);
		mysqli_stmt_close($stmt);

		if ($exists) {
			$sqlstring = "update user_project set $column = 1 where user_id = ? and project_id = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'ii', $id, $projectid);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id, $projectid]);
			mysqli_stmt_close($stmt);
		}
		else {
			/* insert a fresh row with every flag 0 except the target column */
			$flags = array('project_admin' => 0, 'write_data' => 0, 'view_data' => 0, 'write_phi' => 0, 'view_phi' => 0);
			$flags[$column] = 1;
			$sqlstring = "insert into user_project (user_id, project_id, project_admin, write_data, view_data, write_phi, view_phi) values (?, ?, ?, ?, ?, ?, ?)";
			$params = [$id, $projectid, $flags['project_admin'], $flags['write_data'], $flags['view_data'], $flags['write_phi'], $flags['view_phi']];
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'iiiiiii', ...$params);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
			mysqli_stmt_close($stmt);
		}
	}


	/* -------------------------------------------- */
	/* ------- AddUser ---------------------------- */
	/* -------------------------------------------- */
	function AddUser($username, $password, $fullname, $email, $enabled, $isadmin, $userperms, $instanceid) {
		$isadmin = GetMySQLTinyInt($isadmin);
		$enabled = GetMySQLTinyInt($enabled);
		$userperms = NormalizeUserPermissions($enabled, $isadmin, $userperms);
		$userpermsvalue = (count($userperms) > 0) ? implode(',', $userperms) : null;
		$logintype = "Standard";
		$sessioninstanceid = (int)$_SESSION['instanceid'];

		if (!IsValidUsername($username)) {
			Error("Username can only contain letters, numbers, and the characters . _ @ + - (maximum 45 characters). The user was not added.");
			return;
		}

		/* insert the new user (the empty '' columns are literals) */
		$sqlstring = "insert into users (username, password, login_type, user_instanceid, user_fullname, user_firstname, user_midname, user_lastname, user_institution, user_country, user_email, user_email2, user_address1, user_address2, user_city, user_state, user_zip, user_phone1, user_phone2, user_website, user_dept, user_lastlogin, user_logincount, user_enabled, user_isadmin, user_permissions) values (?, sha1(?), ?, ?, ?, '', '', '', '', '', ?, '', '', '', '', '', '', '', '', '', '', now(), 0, ?, ?, ?)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		$params = [$username, $password, $logintype, $sessioninstanceid, $fullname, $email, $enabled, $isadmin, $userpermsvalue];
		mysqli_stmt_bind_param($stmt, 'sssissiis', ...$params);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username, '[password]', $logintype, $sessioninstanceid, $fullname, $email, $enabled, $isadmin, $userpermsvalue]);
		mysqli_stmt_close($stmt);
		$id = mysqli_insert_id($GLOBALS['linki']);

		/* add the new user to the current instance */
		$sqlstring = "insert into user_instance (user_id, instance_id, isdefaultinstance, instance_joinrequest) values (?, ?, 0, 0)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', $id, $sessioninstanceid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id, $sessioninstanceid]);
		mysqli_stmt_close($stmt);

		/* API key follows the API_ACCESS permission */
		SyncApiKey($username, in_array('API_ACCESS', $userperms, true), $isadmin);

		/* don't assign any project permissions to a new user by default, it must be done manually */

		Notice(htmlspecialchars($username) . " added");
	}


	/* -------------------------------------------- */
	/* ------- DeleteUser ------------------------- */
	/* -------------------------------------------- */
	function DeleteUser($id) {
		$sqlstring = "update users set user_deleted = 1, user_enabled = 0 where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);

		/* public dataset access isn't kept for deleted users. The datasets they were listed on stay
		   restricted if anyone else is listed (see PublicDatasetAccessSQL() in functions.php). A dataset
		   where they were the only one listed becomes open to every logged-in user, so warn about those */
		$sqlstring = "select d.dataset_name from publicdataset_user g join public_datasets d on d.publicdataset_id = g.publicdataset_id where g.user_id = ? and (select count(*) from publicdataset_user g2 where g2.publicdataset_id = g.publicdataset_id) = 1 order by d.dataset_name";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		$opened = array();
		while ($result && ($row = mysqli_fetch_array($result, MYSQLI_ASSOC))) {
			$opened[] = htmlspecialchars($row['dataset_name'] ?? '');
		}
		mysqli_stmt_close($stmt);

		$sqlstring = "delete from publicdataset_user where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);

		$username = GetUsernameFromID($id);
		Notice(htmlspecialchars($username) . " deleted");
		if (count($opened) > 0) {
			Warning(htmlspecialchars($username) . " was the only user listed for these public datasets, so <b>every logged-in user</b> can now download from them: " . implode(", ", $opened) . ". Restrict them again on the <a href='admindownloads.php'>Public datasets</a> page if needed");
		}
	}


	/* -------------------------------------------- */
	/* ------- ResetUserPassword ------------------ */
	/* -------------------------------------------- */
	/* emails the user a one-time link to choose a new password (see SendPasswordResetLink() in
	   functions.php). The admin never sees or sets the password, and the current password keeps
	   working until the link is used */
	function ResetUserPassword($id) {
		$id = (int)$id;

		$sqlstring = "select username, user_email, login_type, user_enabled from users where user_id = ? and (user_deleted is null or user_deleted = 0)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);

		if (!$row) { Error("User not found"); return; }

		$username = $row['username'];
		$email = trim($row['user_email'] ?? '');

		if ($row['login_type'] != "Standard") {
			Error("The password for " . htmlspecialchars($username) . " is not stored in NiDB (login type " . htmlspecialchars($row['login_type'] ?? '') . "), so it can't be reset here");
			return;
		}
		/* the reset link is only accepted for enabled accounts */
		if ($row['user_enabled'] != 1) {
			Error(htmlspecialchars($username) . " is disabled. Enable the account before sending a password reset link.");
			return;
		}
		if (($email == "") || (!filter_var($email, FILTER_VALIDATE_EMAIL))) {
			Error(htmlspecialchars($username) . " does not have a valid email address, so no reset link was sent");
			return;
		}

		if (SendPasswordResetLink($id, $email, true))
			Notice("A password reset link for " . htmlspecialchars($username) . " was emailed to " . htmlspecialchars($email) . ". It can be used once, and expires in 1 hour.");
		else
			Error("The email to " . htmlspecialchars($email) . " could not be sent, so no reset link was issued");
	}


	/* -------------------------------------------- */
	/* ------- EnableUser ------------------------- */
	/* -------------------------------------------- */
	function EnableUser($id) {
		$sqlstring = "update users set user_enabled = 1 where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);

		$username = GetUsernameFromID($id);
		Notice(htmlspecialchars($username) . " enabled");
	}


	/* -------------------------------------------- */
	/* ------- DisableUser ------------------------ */
	/* -------------------------------------------- */
	function DisableUser($id) {
		$sqlstring = "update users set user_enabled = 0 where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);

		$username = GetUsernameFromID($id);
		Notice(htmlspecialchars($username) . " disabled");
	}


	/* -------------------------------------------- */
	/* ------- MakeAdminUser ---------------------- */
	/* -------------------------------------------- */
	function MakeAdminUser($id) {
		$sqlstring = "update users set user_isadmin = 1 where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);

		$username = GetUsernameFromID($id);
		Notice(htmlspecialchars($username) . " set as admin");
	}


	/* -------------------------------------------- */
	/* ------- MakeNotAdminUser ------------------- */
	/* -------------------------------------------- */
	function MakeNotAdminUser($id) {
		$sqlstring = "update users set user_isadmin = 0 where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);

		$username = GetUsernameFromID($id);
		Notice(htmlspecialchars($username) . " unset as admin");
	}
	
	
	/* -------------------------------------------- */
	/* ------- ApproveSignup ---------------------- */
	/* -------------------------------------------- */
	/* turns a verified self-signup (users_pending, see signup.php and v.php) into an enabled Standard
	   account in instance $instanceid, and deletes the pending row. This is the only place a self-signup
	   becomes an account. Done in a transaction with the pending row locked, so two admins approving at
	   once can't create two accounts */
	function ApproveSignup($pendingid, $instanceid) {
		$pendingid = (int)$pendingid;
		$instanceid = (int)$instanceid;

		$sqlstring = "select instance_name from instance where instance_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $instanceid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$instanceid]);
		$inst = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		if (!$inst) {
			Error("Select the instance the new account should belong to. The signup was not approved.");
			return;
		}

		MySQLiQuery("start transaction", __FILE__, __LINE__);

		/* only verified signups that haven't expired (7 days) can be approved */
		$sqlstring = "select * from users_pending where user_id = ? and email_verified = 1 and password is not null and signupdate >= date_sub(now(), interval 7 day) for update";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $pendingid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$pendingid]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		if (!$row) {
			MySQLiQuery("rollback", __FILE__, __LINE__);
			Error("That signup was not found. It may have been approved or rejected already, expired, or not been verified yet.");
			return;
		}

		$username = (string)$row['username'];
		$email = (string)$row['user_email'];
		if ((!IsValidUsername($username)) || (strcasecmp($username, $email) != 0)) {
			MySQLiQuery("rollback", __FILE__, __LINE__);
			Error("The signup for " . htmlspecialchars($email) . " has an invalid username, so it was not approved. Reject it.");
			return;
		}

		/* the address may have become an account another way since the signup */
		$sqlstring = "select count(*) 'count' from users where username = ? or user_email = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ss', $username, $email);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username, $email]);
		$existing = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		if ((int)$existing['count'] > 0) {
			MySQLiQuery("rollback", __FILE__, __LINE__);
			Error("An account with the username or email " . htmlspecialchars($email) . " already exists, so the signup was not approved. Reject it.");
			return;
		}

		$fullname = trim((string)$row['user_fullname']);
		if ($fullname == "") {
			$fullname = trim(preg_replace('/\s+/', ' ', $row['user_firstname'] . " " . $row['user_midname'] . " " . $row['user_lastname']));
		}

		/* the password column already holds the sha1 the person chose in v.php (N109), so it is copied as is.
		   The account is enabled, not an admin, with no project permissions (those are given by hand) */
		$sqlstring = "insert into users (username, password, login_type, user_instanceid, user_fullname, user_firstname, user_midname, user_lastname, user_institution, user_country, user_email, user_email2, user_address1, user_address2, user_city, user_state, user_zip, user_phone1, user_phone2, user_website, user_dept, user_lastlogin, user_logincount, user_enabled, user_isadmin) values (?, ?, 'Standard', ?, ?, ?, ?, ?, ?, ?, ?, '', '', '', '', '', '', '', '', '', '', null, 0, 1, 0)";
		$params = [$username, $row['password'], $instanceid, $fullname, $row['user_firstname'], $row['user_midname'], $row['user_lastname'], $row['user_institution'], $row['user_country'], $email];
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ssisssssss', ...$params);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username, '[password]', $instanceid, $fullname, $row['user_firstname'], $row['user_midname'], $row['user_lastname'], $row['user_institution'], $row['user_country'], $email]);
		$newuserid = (int)mysqli_insert_id($GLOBALS['linki']);
		mysqli_stmt_close($stmt);

		$sqlstring = "insert into user_instance (user_id, instance_id, isdefaultinstance, instance_joinrequest) values (?, ?, 1, 0)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', $newuserid, $instanceid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$newuserid, $instanceid]);
		mysqli_stmt_close($stmt);

		$sqlstring = "delete from users_pending where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $pendingid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$pendingid]);
		mysqli_stmt_close($stmt);

		LogSignupDecision('selfsignupapproved', $newuserid, $instanceid, "Approved the self-signup for $email (pending id $pendingid) into instance " . $inst['instance_name']);

		MySQLiQuery("commit", __FILE__, __LINE__);

		$siteurl = $GLOBALS['cfg']['siteurl'] ?? '';
		$body = "<b>Your NiDB account has been approved</b><br><br>You can now log in to $siteurl with your email address and the password you chose: <a href=\"$siteurl/login.php\">$siteurl/login.php</a><br><br>An administrator gives access to projects separately.";
		$sent = SendEmail($email, 'Your NiDB account has been approved', $body, 0);

		Notice("The signup for " . htmlspecialchars($email) . " was approved, and the account was added to the " . htmlspecialchars($inst['instance_name']) . " instance. It has no project permissions yet." . ($sent ? "" : " The approval email could not be sent; let the person know yourself."));
	}


	/* -------------------------------------------- */
	/* ------- RejectSignup ----------------------- */
	/* -------------------------------------------- */
	/* deletes a pending self-signup (verified or not). Nothing is emailed to the person; the only record
	   kept is the changelog entry */
	function RejectSignup($pendingid) {
		$pendingid = (int)$pendingid;

		$sqlstring = "select user_email from users_pending where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $pendingid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$pendingid]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		if (!$row) {
			Error("That signup was not found. It may have been approved or rejected already, or expired.");
			return;
		}
		$email = (string)$row['user_email'];

		$sqlstring = "delete from users_pending where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $pendingid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$pendingid]);
		$deleted = mysqli_stmt_affected_rows($stmt);
		mysqli_stmt_close($stmt);

		if ($deleted > 0) {
			LogSignupDecision('selfsignuprejected', null, null, "Rejected the self-signup for $email (pending id $pendingid)");
		}
		Notice("The signup for " . htmlspecialchars($email) . " was rejected and deleted");
	}


	/* -------------------------------------------- */
	/* ------- LogSignupDecision ------------------ */
	/* -------------------------------------------- */
	/* records who approved or rejected a self-signup in the changelog table */
	function LogSignupDecision($event, $affecteduserid, $instanceid, $desc) {
		$performingid = (int)($_SESSION['userid'] ?? 0);
		$performingname = substr((string)($_SESSION['username'] ?? ''), 0, 50);
		$sqlstring = "insert into changelog (performing_userid, performing_username, affected_userid, affected_instanceid1, change_datetime, change_event, change_desc) values (?, ?, ?, ?, now(), ?, ?)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'isiiss', $performingid, $performingname, $affecteduserid, $instanceid, $event, $desc);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$performingid, $performingname, $affecteduserid, $instanceid, $event, $desc]);
		mysqli_stmt_close($stmt);
	}


	/* -------------------------------------------- */
	/* ------- GetPendingSignups ------------------ */
	/* -------------------------------------------- */
	/* returns the self-signups from the last 7 days, verified ones first */
	function GetPendingSignups() {
		$rows = array();
		$result = MySQLiQuery("select user_id, user_email, user_fullname, user_firstname, user_midname, user_lastname, user_institution, user_country, signupdate, email_verified, verify_date, date_add(signupdate, interval 7 day) 'expires' from users_pending where signupdate >= date_sub(now(), interval 7 day) order by email_verified desc, signupdate", __FILE__, __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$rows[] = $row;
		}
		return $rows;
	}


	/* -------------------------------------------- */
	/* ------- DisplayPendingSignups -------------- */
	/* -------------------------------------------- */
	/* the Pending Signups tab: self-signups from the last 7 days. Verified ones can be approved into an
	   instance, and any can be rejected. $rows comes from GetPendingSignups() */
	function DisplayPendingSignups($rows) {
		$countries = GetCountryList();

		$instances = array();
		$defaultinstanceid = 0;
		$result = MySQLiQuery("select instance_id, instance_name, instance_default from instance order by instance_name", __FILE__, __LINE__);
		while ($inst = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$instances[(int)$inst['instance_id']] = $inst['instance_name'];
			if ($inst['instance_default'] == 1) { $defaultinstanceid = (int)$inst['instance_id']; }
		}
		?>
		<p style="color: #555">People who signed up on the signup page. They have no access of any kind until approved here. Signups are deleted 7 days after they were made, whether or not they were verified. Approving creates an enabled account in the instance you choose, with no project permissions. Rejecting deletes the signup and sends no email.</p>
		<table id="table-fourth" class="ui celled selectable compact table">
			<thead>
				<th align="left">Email</th>
				<th>Full name</th>
				<th>Institution</th>
				<th>Country</th>
				<th>Signed up</th>
				<th>Email verified</th>
				<th>Deleted after</th>
				<th>Action</th>
			</thead>
			<tbody>
			<? foreach ($rows as $row) {
				$pendingid = (int)$row['user_id'];
				$email = trim((string)$row['user_email']);
				$fullname = trim((string)$row['user_fullname']);
				if ($fullname == "") {
					$fullname = trim(preg_replace('/\s+/', ' ', $row['user_firstname'] . " " . $row['user_midname'] . " " . $row['user_lastname']));
				}
				$verified = ((int)$row['email_verified'] == 1);
				?>
				<tr data-username="<?=htmlspecialchars($email)?>" data-fullname="<?=htmlspecialchars($fullname)?>" data-email="<?=htmlspecialchars($email)?>">
					<td><?=htmlspecialchars($email)?></td>
					<td><?=htmlspecialchars($fullname)?></td>
					<td><?=htmlspecialchars((string)$row['user_institution'])?></td>
					<td><?=htmlspecialchars($countries[$row['user_country']] ?? (string)$row['user_country'])?></td>
					<td><?=htmlspecialchars((string)$row['signupdate'])?></td>
					<td><? if ($verified) { ?><i class="green check icon"></i><?=htmlspecialchars((string)$row['verify_date'])?><? } else { ?><span style="color: #888">Not yet</span><? } ?></td>
					<td><?=htmlspecialchars((string)$row['expires'])?></td>
					<td style="white-space: nowrap">
						<? if ($verified) { ?>
						<form method="post" action="adminusers.php" style="display: inline" onsubmit="return confirm(<?=htmlspecialchars(json_encode("Approve the signup for $email? They will be able to log in."), ENT_QUOTES)?>)">
							<?=CSRFTokenField()?>
							<input type="hidden" name="action" value="approvesignup">
							<input type="hidden" name="pendingid" value="<?=$pendingid?>">
							<select name="approveinstanceid" required>
								<option value="">Instance...</option>
								<? foreach ($instances as $instid => $instname) { ?>
								<option value="<?=$instid?>" <? if ($instid == $defaultinstanceid) { echo "selected"; } ?>><?=htmlspecialchars($instname)?></option>
								<? } ?>
							</select>
							<button type="submit" class="ui small green button">Approve</button>
						</form>
						<? } ?>
						<? PostActionButton("adminusers.php", array('action' => 'rejectsignup', 'pendingid' => $pendingid), 'Reject', 'ui small red basic button', "Reject and delete the signup for $email? No email is sent."); ?>
					</td>
				</tr>
			<? } ?>
			</tbody>
		</table>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayUserForm -------------------- */
	/* -------------------------------------------- */
	function DisplayUserForm($type, $id) {

		/* defaults so the "add" form doesn't reference undefined vars */
		$username = $email = $fullname = $login_type = "";
		$enabled = $isadmin = 0;
		$enabledcheck = $isadmincheck = "";
		$userperms = array();

		/* populate the fields if this is an edit */
		if ($type == "edit") {
			$id = (int)$id;
			$sqlstring = "select * from users where user_id = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'i', $id);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			mysqli_stmt_close($stmt);
			if (!$row) { Error("User not found"); return; }
			$username = $row['username'];
			$email = $row['user_email'];
			$fullname = $row['user_fullname'];
			$login_type = $row['login_type'];
			//$instanceid = $row['user_instanceid'];
			$enabled = $row['user_enabled'];
			$isadmin = $row['user_isadmin'];
			if ($enabled == 1) $enabledcheck = "checked";
			if ($isadmin == 1) $isadmincheck = "checked";
			$userperms = GetUserPermissionsFromRow($row);

			$formaction = "update";
			$formtitle = "Updating " . htmlspecialchars($username);
			$submitbuttonlabel = "Update";
		}
		else {
			$formaction = "add";
			$enabledcheck = "checked"; /* new users are enabled unless unchecked */
			$formtitle = "Adding new user to the <b>" . htmlspecialchars((string)($_SESSION['instancename'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE) . "</b> instance";
			$submitbuttonlabel = "Add";
		}
		
	?>
		<style type="text/css">
			td label { 
			   display: block;
			}
			.checkcell {
				border-left: 1px solid #ccc;
			}
		</style>
		<div class="ui text container">
			<div class="ui top attached raised segment">
				<i class="user plus icon"></i>
				<?=$formtitle?>
			</div>
			
			<form method="post" action="adminusers.php" autocomplete="off" class="ui form raised bottom attached segment">
			<input type="hidden" name="action" value="<?=$formaction?>">
			<input type="hidden" name="id" value="<?=$id?>">
			<?=CSRFTokenField()?>

			<h3 class="ui header">User Information</h3>
			
			<script>
				function CheckUserExists() {
					var xhttp = new XMLHttpRequest();
					xhttp.onreadystatechange = function() {
						if (this.readyState == 4 && this.status == 200) {
							document.getElementById("usercheckresult").innerHTML = this.responseText;
						}
					};
					var username = document.getElementById("username").value;
					xhttp.open("GET", "ajaxapi.php?action=checkuser&username=" + username, true);
					xhttp.send();
				}
			</script>

			<? if ($type != 'edit') { ?>
			<div class="field">
				<label>Username</label>
				<div class="field">
					<input type="text" name="username" id="username" onKeyUp="CheckUserExists()" value="<?=htmlspecialchars($username)?>" required placeholder="Username or email address">
					<span id="usercheckresult"></span>
				</div>
			</div>
			<? } ?>

			<div class="field">
				<label>Full name</label>
				<div class="field">
					<input type="text" name="fullname" value="<?=htmlspecialchars($fullname)?>" required placeholder="Full name">
				</div>
			</div>
			<? if (($login_type == "Standard") || ($type == "add")) { ?>
			<div class="two fields">
				<div class="field">
					<label>Password</label>
					<div class="field">
						<input type="password" name="password" id="password" autocomplete="new-password">
					</div>
				</div>
				
				<div class="field">
					<label>Re-enter password</label>
					<div class="field">
						<input type="password" name="password-check" id="password-check" autocomplete="new-password">
					</div>
				</div>
			</div>
			<? } ?>
			<div class="field">
				<label>Email</label>
				<div class="field">
					<input type="text" name="email" value="<?=htmlspecialchars($email)?>" required placeholder="Email">
				</div>
			</div>
			<h3 class="ui header">User Permissions</h3>
			<div class="field">
				<div class="ui checkbox">
					<input type="checkbox" name="enabled" id="enabled" value="1" <?=$enabledcheck?>>
					<label for="enabled">Enabled</label>
				</div>
			</div>
			<div class="ui divider"></div>
			<div class="ui three column grid" style="margin-bottom: 0">
				<? foreach (UserPermissionLabels() as $perm => $label) { ?>
				<div class="column">
					<div class="ui checkbox userpermbox">
						<input type="checkbox" name="userperms[]" class="userperm" id="userperm_<?=$perm?>" value="<?=$perm?>" <?=in_array($perm, $userperms, true) ? "checked" : ""?>>
						<label for="userperm_<?=$perm?>"><?=htmlspecialchars($label)?></label>
					</div>
				</div>
				<? } ?>
			</div>
			<div class="ui divider"></div>
			<div class="field">
				<div class="ui checkbox userpermbox">
					<input type="checkbox" name="isadmin" id="isadmin" value="1" <?=$isadmincheck?>>
					<label for="isadmin">NiDB admin</label>
				</div>
			</div>

			<script type="text/javascript">
			/* user permission rules (also applied on the server in NormalizeUserPermissions()):
			   - not Enabled: every other user permission and NiDB admin are unchecked and locked
			   - Downloads ONLY: unchecks every other user permission and NiDB admin
			   - checking any other user permission or NiDB admin unchecks Downloads ONLY */
			$(document).ready(function() {
				var $others = $(".userperm, #isadmin").not("#userperm_DOWNLOADS_ONLY");

				function ApplyEnabled() {
					var enabled = $("#enabled").prop("checked");
					$(".userperm, #isadmin").each(function() {
						if (!enabled) $(this).prop("checked", false);
						$(this).prop("disabled", !enabled);
						$(this).closest(".userpermbox").toggleClass("disabled", !enabled);
					});
				}

				$("#enabled").on("change", ApplyEnabled);
				$("#userperm_DOWNLOADS_ONLY").on("change", function() {
					if (this.checked) $others.prop("checked", false);
				});
				$others.on("change", function() {
					if (this.checked) $("#userperm_DOWNLOADS_ONLY").prop("checked", false);
				});
				ApplyEnabled();
			});
			</script>

			<? if ($type == 'edit') { ?>
				<script type="text/javascript">
				$(document).ready(function() {
					/* check the matching passwords */
					$("#submit").click(function(){
						$(".error").hide();
						var hasError = false;
						var passwordVal = $("#password").val();
						var checkVal = $("#password-check").val();

						if (passwordVal != checkVal ) {
							$("#password-check").after('<span class="error">Passwords do not match.</span>');
							hasError = true;
						}
						if(hasError == true) {return false;}
					});
					$("#allprojectadmin").click(function() {
						var checked_status = this.checked;
						$(".projectadmin").find("input[type='checkbox']").each(function() {
							this.checked = checked_status;
						});
					});
					$("#allmodifydata").click(function() {
						var checked_status = this.checked;
						$(".modifydata").find("input[type='checkbox']").each(function() {
							this.checked = checked_status;
						});
						/* Edit implies View */
						if (checked_status) {
							$("#allviewdata").prop("checked", true);
							$(".viewdata").find("input[type='checkbox']").prop("checked", true);
						}
					});
					$("#allviewdata").click(function() {
						var checked_status = this.checked;
						$(".viewdata").find("input[type='checkbox']").each(function() {
							this.checked = checked_status;
						});
						/* can't have Edit without View */
						if (!checked_status) {
							$("#allmodifydata").prop("checked", false);
							$(".modifydata").find("input[type='checkbox']").prop("checked", false);
						}
					});
					$("#allmodifyphi").click(function() {
						var checked_status = this.checked;
						$(".modifyphi").find("input[type='checkbox']").each(function() {
							this.checked = checked_status;
						});
						/* Edit implies View */
						if (checked_status) {
							$("#allviewphi").prop("checked", true);
							$(".viewphi").find("input[type='checkbox']").prop("checked", true);
						}
					});
					$("#allviewphi").click(function() {
						var checked_status = this.checked;
						$(".viewphi").find("input[type='checkbox']").each(function() {
							this.checked = checked_status;
						});
						/* can't have Edit without View */
						if (!checked_status) {
							$("#allmodifyphi").prop("checked", false);
							$(".modifyphi").find("input[type='checkbox']").prop("checked", false);
						}
					});
					/* per-project: checking Edit also checks View, unchecking View also unchecks Edit */
					$(".modifydata input[type='checkbox']").change(function() {
						if (this.checked) $(this).closest("tr").find(".viewdata input[type='checkbox']").prop("checked", true);
					});
					$(".viewdata input[type='checkbox']").change(function() {
						if (!this.checked) $(this).closest("tr").find(".modifydata input[type='checkbox']").prop("checked", false);
					});
					$(".modifyphi input[type='checkbox']").change(function() {
						if (this.checked) $(this).closest("tr").find(".viewphi input[type='checkbox']").prop("checked", true);
					});
					$(".viewphi input[type='checkbox']").change(function() {
						if (!this.checked) $(this).closest("tr").find(".modifyphi input[type='checkbox']").prop("checked", false);
					});
					/* show/hide projects for each instance */
					$(".instances").click(function() {
						if (this.checked) {
							$(".chkInstance" + this.value).attr("disabled",false);
							$(".projects" + this.value).css("background-color","#fff");
							$(".projects" + this.value).css("color", 'darkblue');
						}
						else {
							$(".chkInstance" + this.value).attr("disabled",true);
							$(".projects" + this.value).css("background-color", '#eee');
							$(".projects" + this.value).css("color", '#777');
						}
					});
				});
				</script>
			
			<!--<i class="question circle outline icon" title="<b>Project admin</b><br><br>User has the following permissions for the selected projects:<ul><li>Assign admin permissions to users<li>Modify all data<li>View all data<li>Modify PHI/PII<li>View PHI/PII"></i>-->
			<h3 class="ui header">Project Permissions</h3>
			<table class="ui small celled selectable grey compact table">
				<thead>
					<tr>
						<th></th>
						<th></th>
						<th colspan="2" class="center aligned">Data</th>
						<th colspan="2" class="center aligned">PHI &amp; Demographics</th>
					</tr>
					<tr>
						<th>Select/unselect all</th>
						<th class="right aligned">Project admin <label><input type="checkbox" id="allprojectadmin"></label></th>
						<th class="right aligned">Edit &nbsp;<label><input type="checkbox" id="allmodifydata"></label></th>
						<th class="right aligned">View &nbsp;<label><input type="checkbox" id="allviewdata"></label></th>
						<th class="right aligned">Edit &nbsp;<label><input type="checkbox" id="allmodifyphi"></label></th>
						<th class="right aligned">View &nbsp;<label><input type="checkbox" id="allviewphi"></label></th>
					</tr>
				</thead>
				<tbody>
				<?
					$instanceids = array();
					$sqlstring = "select * from user_instance where user_id = ?";
					$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
					mysqli_stmt_bind_param($stmt, 'i', $id);
					$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
					while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
						$instanceids[] = $row['instance_id'];
					}
					mysqli_stmt_close($stmt);
					
					/* start listing all instances and projects */
					$sqlstring = "select * from instance order by instance_name";
					$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
					while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
						$instance_id = $row['instance_id'];
						$instance_uid = $row['instance_uid'];
						$instance_name = $row['instance_name'];
						
						$checked = "";
						if (is_array($instanceids)) {
							if (in_array($instance_id,$instanceids)) {	
								$checked = "checked";
							}
						}
						else {
							if ($instanceids == $instance_id) {
								$checked = "checked";
							}
						}
						?>
						<tr>
							<td colspan="7"><label><input type="checkbox" value="<?=$instance_id?>" name="instanceid[]" class="instances" id="instance<?=$instance_id;?>" <?=$checked?>> <b><?=htmlspecialchars((string)($instance_name ?? ''), ENT_QUOTES | ENT_SUBSTITUTE)?></b></label></td>
						</tr>
						<?
							$bgcolor = "#EEFFEE";
							$sqlstringA = "select * from projects where instance_id = ? order by project_name";
							$stmtA = mysqli_prepare($GLOBALS['linki'], $sqlstringA);
							mysqli_stmt_bind_param($stmtA, 'i', $instance_id);
							$resultA = MySQLiBoundQuery($stmtA, __FILE__, __LINE__, $sqlstringA, [$instance_id]);
							mysqli_stmt_close($stmtA);
							while ($rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC)) {

								$project_id = $rowA['project_id'];
								$project_name = $rowA['project_name'];
								$project_costcenter = $rowA['project_costcenter'];

								/* defaults so the add form (no existing rows) doesn't hit undefined vars */
								$project_admin = $view_data = $view_phi = $write_data = $write_phi = "";
								if ((int)$id > 0) {
									$sqlstringB = "select * from user_project where user_id = ? and project_id = ?";
									$stmtB = mysqli_prepare($GLOBALS['linki'], $sqlstringB);
									mysqli_stmt_bind_param($stmtB, 'ii', $id, $project_id);
									$resultB = MySQLiBoundQuery($stmtB, __FILE__, __LINE__, $sqlstringB, [$id, $project_id]);
									mysqli_stmt_close($stmtB);
									if (mysqli_num_rows($resultB) > 0) {
										$rowB = mysqli_fetch_array($resultB, MYSQLI_ASSOC);
										$project_admin = $rowB['project_admin'];
										$view_data = $rowB['view_data'];
										$view_phi = $rowB['view_phi'];
										$write_data = $rowB['write_data'];
										$write_phi = $rowB['write_phi'];
									}
									else {
										$project_admin = "";
										$view_data = "";
										$view_phi = "";
										$write_data = "";
										$write_phi = "";
									}
								}
								/* Edit implies View - show View checked even if an older row only has the write flag */
								if ($write_data) $view_data = 1;
								if ($write_phi) $view_phi = 1;
								
								?>
								<script type="text/javascript">
								$(document).ready(function() {
									$(".projectadmin<?=$project_id?>").click(function() {
										var checked_status = this.checked;
										$(".project<?=$project_id?>").prop("checked", checked_status);
										});
									});
								</script>

								<tr style="color: darkblue; font-size:11pt;" class="projects<?=$instance_id?>">
									<td><?=htmlspecialchars($project_name)?> (<tt><?=htmlspecialchars($project_costcenter ?? '')?></tt>)</td>
									<td class="projectadmin checkcell right aligned">
										<label><input type="checkbox" class="chkInstance<?=$instance_id?> projectadmin<?=$project_id?>" name="projectadmin[]" value="<?=$project_id?>" <?if ($project_admin) echo "checked"; ?> <?if ($type == "add") echo "checked"; ?>></label>
									</td>
									<td class="modifydata checkcell right aligned">
										<label><input type="checkbox" class="chkInstance<?=$instance_id?> project<?=$project_id?>" name="modifydata[]" value="<?=$project_id?>" <?if ($write_data) echo "checked"; ?> <?if ($type == "add") echo "checked"; ?>></label>
									</td>
									<td class="viewdata checkcell right aligned">
										<label><input type="checkbox" class="chkInstance<?=$instance_id?> project<?=$project_id?>" name="viewdata[]" value="<?=$project_id?>" <?if ($view_data) echo "checked"; ?> <?if ($type == "add") echo "checked"; ?>></label>
									</td>
									<td class="modifyphi checkcell right aligned">
										<label><input type="checkbox" class="chkInstance<?=$instance_id?> project<?=$project_id?>" name="modifyphi[]" value="<?=$project_id?>" <?if ($write_phi) echo "checked"; ?> <?if ($type == "add") echo "checked"; ?>></label>
									</td>
									<td class="viewphi checkcell right aligned">
										<label><input type="checkbox" class="chkInstance<?=$instance_id?> project<?=$project_id?>" name="viewphi[]" value="<?=$project_id?>" <?if ($view_phi) echo "checked"; ?> <?if ($type == "add") echo "checked"; ?>></label>
									</td>
								</tr>
								<?
								if ($bgcolor == "#EEFFEE") { $bgcolor = "#FFFFFF"; }
								elseif ($bgcolor == "#FFFFFF") { $bgcolor = "#EEFFEE"; }
							}
						}
					?>
					</table>
			<? } ?>
			<br><br>
			<div class="ui two column grid">
				<div class="column">
					<? if ($type == 'edit') { ?>
						<input type="hidden" name="username" value="<?=htmlspecialchars($username)?>">
						<!-- submits the separate deleteuserform below (forms can't be nested) -->
						<button class="ui red button" type="submit" form="deleteuserform" onclick="return confirm('Are you sure you want to delete this user?')"><i class="trash icon"></i>Delete User</button>
						<? if ($login_type == "Standard") { ?>
						<!-- submits the separate resetpasswordform below (forms can't be nested) -->
						<button class="ui orange button" type="submit" form="resetpasswordform" title="Email <?=htmlspecialchars($email)?> a one-time link (valid 1 hour) to choose a new password" onclick="return confirm('Email <?=htmlspecialchars(addslashes($username), ENT_QUOTES)?> a password reset link at <?=htmlspecialchars(addslashes($email), ENT_QUOTES)?>? The link can be used once and expires in 1 hour. Their current password keeps working until it is used.')"><i class="key icon"></i>Email Password Reset Link</button>
						<? } ?>
					<? } ?>
				</div>
				<div class="column" align="right">
					<a class="ui button" href="adminusers.php">Cancel</a>
					<input class="ui primary button" type="submit" id="submit" value="<?=$submitbuttonlabel?>">
				</div>
			</div>
			</form>
			<? if ($type == 'edit') { ?>
			<form method="post" action="adminusers.php" id="deleteuserform">
				<input type="hidden" name="action" value="delete">
				<input type="hidden" name="id" value="<?=$id?>">
				<?=CSRFTokenField()?>
			</form>
			<? } ?>
			<? if (($type == 'edit') && ($login_type == "Standard")) { ?>
			<form method="post" action="adminusers.php" id="resetpasswordform">
				<input type="hidden" name="action" value="resetpassword">
				<input type="hidden" name="id" value="<?=$id?>">
				<?=CSRFTokenField()?>
			</form>
			<? } ?>
		</div>
	<?
	}

	/* -------------------------------------------- */
	/* ------- IsSiteAdminAccount ---------------- */
	/* -------------------------------------------- */
	function IsSiteAdminAccount($id) {
		$id = (int)$id;
		$sqlstring = "select user_issiteadmin from users where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		$row = ($result) ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		mysqli_stmt_close($stmt);
		return (($row['user_issiteadmin'] ?? 0) == 1);
	}


	/* -------------------------------------------- */
	/* ------- CanManageUser ---------------------- */
	/* -------------------------------------------- */
	/* site admins can manage every account; admins can manage every account except site admins (N90) */
	function CanManageUser($id) {
		return (isSiteAdmin() || !IsSiteAdminAccount($id));
	}


	/* -------------------------------------------- */
	/* ------- UserEnableToggle ------------------- */
	/* -------------------------------------------- */
	/* the enable/disable toggle in the user lists: a POST form with the CSRF token (N89).
	   Disabling asks for confirmation; enabling is one click */
	function UserEnableToggle($id, $username, $enabled, $protected = false) {
		/* site-admin accounts are read-only for admins: show the state without a button (N90) */
		if ($protected) {
			if ($enabled)
				echo '<i class="large grey toggle on icon" title="Enabled. Only a site admin can change this account"></i>';
			else
				echo '<i class="large grey toggle off icon" title="Disabled. Only a site admin can change this account"></i>';
			return;
		}

		if ($enabled)
			PostActionButton("adminusers.php", array('action' => 'disable', 'id' => (int)$id), '<i class="large green toggle on icon"></i>', '', "Disable $username?", "Enabled. Click to disable");
		else
			PostActionButton("adminusers.php", array('action' => 'enable', 'id' => (int)$id), '<i class="large red toggle off icon"></i>', '', '', "Disabled. Click to enable");
	}


	/* -------------------------------------------- */
	/* ------- DisplayUserList -------------------- */
	/* -------------------------------------------- */
	function DisplayUserList() {
		ShowFlashMessage(); /* show any message from a mutating action that redirected here (PRG) */
		$viewerissiteadmin = isSiteAdmin();
		$pendingsignups = GetPendingSignups();
		$numverified = 0;
		foreach ($pendingsignups as $p) {
			if ((int)$p['email_verified'] == 1) { $numverified++; }
		}
	?>

	<script>
		$(document).ready(function() {
			$('.menu .item').tab();
			$('.tabular.menu .item').tab();
		});

		function filterUsers() {
			var term = document.getElementById('userSearch').value.toLowerCase().trim();
			var tabs = [
				{ tableId: 'table-first',  badgeId: 'badge-first'  },
				{ tableId: 'table-second', badgeId: 'badge-second' },
				{ tableId: 'table-third',  badgeId: 'badge-third'  },
				{ tableId: 'table-fourth', badgeId: 'badge-fourth' },
			];
			tabs.forEach(function(tab) {
				var table = document.getElementById(tab.tableId);
				var rows  = table.querySelectorAll('tbody tr');
				var count = 0;
				rows.forEach(function(row) {
					if (term === '') {
						row.style.display = '';
					} else {
						var u = (row.dataset.username || '').toLowerCase();
						var f = (row.dataset.fullname  || '').toLowerCase();
						var e = (row.dataset.email     || '').toLowerCase();
						var match = u.indexOf(term) !== -1 || f.indexOf(term) !== -1 || e.indexOf(term) !== -1;
						row.style.display = match ? '' : 'none';
						if (match) count++;
					}
				});
				var badge = document.getElementById(tab.badgeId);
				if (term === '') {
					badge.style.display = 'none';
				} else {
					badge.className    = count > 0 ? 'ui red label' : 'ui grey label';
					badge.textContent  = count;
					badge.style.display = '';
				}
			});
		}
	</script>

	<div style="padding: 0px 50px">
	<div style="display:flex; align-items:center; gap:12px; margin-bottom:16px">
		<button class="ui primary large button" onClick="window.location.href='adminusers.php?action=addform'; return false;"><i class="plus square outline icon"></i>Add User</button>
		<input type="text" id="userSearch" oninput="filterUsers()" placeholder="Search by username, name, or email..." style="padding:8px 12px; font-size:14px; border:1px solid #ccc; border-radius:4px; width:320px">
	</div>

	<div class="ui top attached tabular menu large">
		<a class="item active" data-tab="first">Users in the <?=htmlspecialchars((string)($_SESSION['instancename'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE)?> Instance &nbsp;<span id="badge-first" class="ui label" style="display:none"></span></a>
		<a class="item" data-tab="second">All Other Users &nbsp;<span id="badge-second" class="ui label" style="display:none"></span></a>
		<a class="item" data-tab="third">Deleted Users &nbsp;<span id="badge-third" class="ui label" style="display:none"></span></a>
		<a class="item" data-tab="fourth">Pending Signups <? if ($numverified > 0) { ?><span class="ui orange circular label" title="Verified signups waiting for approval"><?=$numverified?></span><? } ?> &nbsp;<span id="badge-fourth" class="ui label" style="display:none"></span></a>
	</div>
	<div class="ui bottom attached tab segment active" data-tab="first">
		<table id="table-first" class="ui celled selectable compact table">
			<thead>
				<th align="left">Username</th>
				<th>Full name</th>
				<th>Email</th>
				<th>Login type</th>
				<th>Last Login</th>
				<th>Login Count</th>
				<th>Enabled</th>
			</thead>
			<tbody>
				<?
					$sessioninstanceid = (int)$_SESSION['instanceid'];
					$sqlstring = "select * from users a left join user_instance b on a.user_id = b.user_id where b.instance_id = ? and (a.user_deleted is null or a.user_deleted <> 1) order by a.username";
					$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
					mysqli_stmt_bind_param($stmt, 'i', $sessioninstanceid);
					$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$sessioninstanceid]);
					mysqli_stmt_close($stmt);
					while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
						$id = $row['user_id'];
						$username = trim($row['username']);
						$fullname = trim($row['user_fullname']);
						$email = trim($row['user_email']);
						$login_type = $row['login_type'];
						$lastlogin = $row['user_lastlogin'];
						$logincount = $row['user_logincount'];
						$enabled = $row['user_enabled'];
						$protected = (!$viewerissiteadmin && (($row['user_issiteadmin'] ?? 0) == 1)); /* N90 */

						if ($username == "")
							$username = "(blank)";
				?>
				<tr data-username="<?=htmlspecialchars($username)?>" data-fullname="<?=htmlspecialchars($fullname)?>" data-email="<?=htmlspecialchars($email)?>">
					<td><? if ($protected) { ?><?=htmlspecialchars($username)?> <span class="ui tiny label" title="Only a site admin can change this account">Site admin</span><? } else { ?><a href="adminusers.php?action=editform&id=<?=$id?>"><?=htmlspecialchars($username)?></a><? } ?></td>
					<td><?=htmlspecialchars($fullname)?></td>
					<td><?=htmlspecialchars($email)?></td>
					<td><?=htmlspecialchars($login_type ?? '')?></td>
					<td><?=$lastlogin?></td>
					<td><?=$logincount?></td>
					<td>
						<? UserEnableToggle($id, $username, $enabled, $protected); ?>
					</td>
				</tr>
				<? } ?>
			</tbody>
		</table>
	</div>
	<div class="ui bottom attached tab segment" data-tab="second">
		<table id="table-second" class="ui celled selectable compact table">
			<thead>
				<th align="left">Username</th>
				<th>Full name</th>
				<th>Email</th>
				<th>Login type</th>
				<th>Last Login</th>
				<th>Login Count</th>
				<th>Enabled</th>
			</thead>
			<tbody>
				<?
					$sessioninstanceid = (int)$_SESSION['instanceid'];
					$sqlstring = "select a.* from users a left join user_instance b on a.user_id = b.user_id where b.instance_id <> ? group by username order by username";
					$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
					mysqli_stmt_bind_param($stmt, 'i', $sessioninstanceid);
					$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$sessioninstanceid]);
					mysqli_stmt_close($stmt);
					while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
						$id = $row['user_id'];
						$username = trim($row['username']);
						$fullname = trim($row['user_fullname']);
						$email = trim($row['user_email']);
						$login_type = $row['login_type'];
						$lastlogin = $row['user_lastlogin'];
						$logincount = $row['user_logincount'];
						$enabled = $row['user_enabled'];
						$protected = (!$viewerissiteadmin && (($row['user_issiteadmin'] ?? 0) == 1)); /* N90 */

						if ($username == "")
							$username = "(blank)";
				?>
				<tr data-username="<?=htmlspecialchars($username)?>" data-fullname="<?=htmlspecialchars($fullname)?>" data-email="<?=htmlspecialchars($email)?>">
					<td><? if ($protected) { ?><?=htmlspecialchars($username)?> <span class="ui tiny label" title="Only a site admin can change this account">Site admin</span><? } else { ?><a href="adminusers.php?action=editform&id=<?=$id?>"><?=htmlspecialchars($username)?></a><? } ?></td>
					<td><?=htmlspecialchars($fullname)?></td>
					<td><?=htmlspecialchars($email)?></td>
					<td><?=htmlspecialchars($login_type ?? '')?></td>
					<td><?=$lastlogin?></td>
					<td><?=$logincount?></td>
					<td>
						<? UserEnableToggle($id, $username, $enabled, $protected); ?>
					</td>
				</tr>
				<? } ?>
			</tbody>
		</table>
	</div>
	<div class="ui bottom attached tab segment" data-tab="third">
		<table id="table-third" class="ui celled selectable compact table">
			<thead>
				<th align="left">Username</th>
				<th>Full name</th>
				<th>Email</th>
				<th>Login type</th>
				<th>Last Login</th>
				<th>Login Count</th>
				<th>Enabled</th>
			</thead>
			<tbody>
				<?
					$sqlstring = "select a.* from users a left join user_instance b on a.user_id = b.user_id where a.user_deleted = 1 group by a.username order by a.username";
					$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
					while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
						$id = $row['user_id'];
						$username = trim($row['username']);
						$fullname = trim($row['user_fullname']);
						$email = trim($row['user_email']);
						$login_type = $row['login_type'];
						$lastlogin = $row['user_lastlogin'];
						$logincount = $row['user_logincount'];
						$enabled = $row['user_enabled'];
						$protected = (!$viewerissiteadmin && (($row['user_issiteadmin'] ?? 0) == 1)); /* N90 */

						if ($username == "")
							$username = "(blank)";
				?>
				<tr data-username="<?=htmlspecialchars($username)?>" data-fullname="<?=htmlspecialchars($fullname)?>" data-email="<?=htmlspecialchars($email)?>">
					<td><? if ($protected) { ?><?=htmlspecialchars($username)?> <span class="ui tiny label" title="Only a site admin can change this account">Site admin</span><? } else { ?><a href="adminusers.php?action=editform&id=<?=$id?>"><?=htmlspecialchars($username)?></a><? } ?></td>
					<td><?=htmlspecialchars($fullname)?></td>
					<td><?=htmlspecialchars($email)?></td>
					<td><?=htmlspecialchars($login_type ?? '')?></td>
					<td><?=$lastlogin?></td>
					<td><?=$logincount?></td>
					<td>
						<? UserEnableToggle($id, $username, $enabled, $protected); ?>
					</td>
				</tr>
				<? } ?>
			</tbody>
		</table>
	</div>
	<div class="ui bottom attached tab segment" data-tab="fourth">
		<? DisplayPendingSignups($pendingsignups); ?>
	</div>
	<?
	}
?>