<?
 // ------------------------------------------------------------------------------
 // NiDB admininstances.php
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
	ob_start(); /* buffer output for POST/Redirect/GET (see functions.php RedirectTo/ShowFlashMessage) */
?>

<html>
	<head>
		<link rel="icon" type="image/png" href="images/squirrel.png">
		<title>NiDB - Manage Instances</title>
	</head>

<body>
	<div id="wrapper">
<?
	require "functions.php";
	require "includes_php.php";
	require "includes_html.php";
	require "nidbapi.php";
	require "menu.php";
	
	/* instances are site-wide, so only site admins can manage them (N106). Other admins set a user's instances in adminusers.php */
	if (!isSiteAdmin()) {
		Error("This account does not have permissions to view this page");
	}
	else {
		/* ----- setup variables ----- */
		/* mutating actions require a POST with this session's CSRF token (C1) */
		$action = GetSafeAction(array('update', 'add', 'setdefaultinstance', 'acceptjoin', 'rejectjoin', 'delete'));
		$id = (int)GetVariable("id");
		$defaultinstanceid = (int)GetVariable("defaultinstanceid");
		$instancename = GetVariable("instancename");
		$users = GetVariable("users");
		$userinstanceid = (int)GetVariable("userinstanceid");
		
		//print_r($_POST);
		
		/* determine action */
		switch ($action) {
			case 'editform':
				DisplayInstanceForm("edit", $id);
				break;
			case 'addform':
				DisplayInstanceForm("add", "");
				break;
			/* mutating actions use POST/Redirect/GET so a refresh/Back doesn't re-submit */
			case 'update':
				ob_start();
				UpdateInstance($id, $instancename, $users);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("admininstances.php");
				break;
			case 'add':
				ob_start();
				AddInstance($instancename);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("admininstances.php");
				break;
			case 'setdefaultinstance':
				ob_start();
				SetDefaultInstance($defaultinstanceid);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("admininstances.php");
				break;
			case 'acceptjoin':
				ob_start();
				AcceptJoin($userinstanceid);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("admininstances.php");
				break;
			case 'rejectjoin':
				ob_start();
				RejectJoin($userinstanceid);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("admininstances.php");
				break;
			case 'delete':
				ob_start();
				DeleteInstance($id);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("admininstances.php");
				break;
			default:
				DisplayInstanceList();
		}
	}	
	
	/* ------------------------------------ functions ------------------------------------ */


	/* -------------------------------------------- */
	/* ------- UpdateInstance --------------------- */
	/* -------------------------------------------- */
	function UpdateInstance($id, $instancename, $users) {
		/* update the instance */
		$sqlstring = "update instance set instance_name = ? where instance_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'si', $instancename, $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$instancename, $id]);
		mysqli_stmt_close($stmt);

		/* add the users to the user_instance table */
		if (is_array($users)) {
			foreach ($users as $userid) {
				$sqlstring = "insert ignore into user_instance (instance_id, user_id) values (?, ?)";
				$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
				mysqli_stmt_bind_param($stmt, 'ii', $id, $userid);
				MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id, $userid]);
				mysqli_stmt_close($stmt);
			}
		}

		?><div align="center"><span class="message"><?=htmlspecialchars($instancename)?> updated</span></div><br><br><?
	}


	/* -------------------------------------------- */
	/* ------- AddInstance ------------------------ */
	/* -------------------------------------------- */
	function AddInstance($instancename) {
		# create a new instance uid
		do {
			$instanceuid = NIDB\CreateUID('I');
			$sqlstring = "SELECT * FROM `instance` WHERE instance_uid = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 's', $instanceuid);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$instanceuid]);
			$count = mysqli_num_rows($result);
			mysqli_stmt_close($stmt);
		} while ($count > 0);

		$sqlstring = "select user_id from users where username = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $GLOBALS['username']);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$GLOBALS['username']]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$ownerid = $row['user_id'];
		mysqli_stmt_close($stmt);

		/* insert the new instance */
		$sqlstring = "insert into instance (instance_uid, instance_name, instance_ownerid) values (?, ?, ?)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'sss', $instanceuid, $instancename, $ownerid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$instanceuid, $instancename, $ownerid]);
		mysqli_stmt_close($stmt);

		?><div align="center"><span class="message"><?=htmlspecialchars($instancename)?> added</span></div><?
	}


	/* -------------------------------------------- */
	/* ------- DeleteInstance --------------------- */
	/* -------------------------------------------- */
	/* refuses to delete the default instance (new logins are added to it), or one that still has projects or
	   groups. The user memberships and join requests are deleted with the instance; a user left with no
	   instance is added to the default one at their next login */
	function DeleteInstance($id) {
		$id = (int)$id;

		$sqlstring = "select instance_name, instance_default, (select count(*) from projects where instance_id = ?) 'numprojects', (select count(*) from `groups` where instance_id = ?) 'numgroups' from instance where instance_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'iii', $id, $id, $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id, $id, $id]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);

		if (!$row) {
			Error("Instance not found");
			return;
		}
		$name = htmlspecialchars($row['instance_name'] ?? '');
		if ($row['instance_default'] == 1) {
			Error("$name is the default instance. Set another instance as the default before deleting it");
			return;
		}
		$numprojects = (int)$row['numprojects'];
		$numgroups = (int)$row['numgroups'];
		if (($numprojects > 0) || ($numgroups > 0)) {
			Error("$name is still in use by $numprojects project(s) and $numgroups group(s). It was not deleted");
			return;
		}

		$sqlstring = "delete from user_instance where instance_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);

		$sqlstring = "delete from instance where instance_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);

		Notice("$name deleted");
	}


	/* -------------------------------------------- */
	/* ------- SetDefaultInstance ----------------- */
	/* -------------------------------------------- */
	function SetDefaultInstance($id) {
		$sqlstring = "update instance set instance_default = 1 where instance_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);

		$sqlstring = "update instance set instance_default = 0 where instance_id <> ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);
	}

	
	/* -------------------------------------------- */
	/* ------- AcceptJoin ------------------------- */
	/* -------------------------------------------- */
	function AcceptJoin($id) {
		$sqlstring = "update user_instance set instance_joinrequest = 0 where userinstance_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);
		?><div class="message">Request accepted</div><?
	}

	
	/* -------------------------------------------- */
	/* ------- RejectJoin ------------------------- */
	/* -------------------------------------------- */
	function RejectJoin($id) {
		$sqlstring = "delete from user_instance where userinstance_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		mysqli_stmt_close($stmt);
		?><div class="message">Request rejected</div><?
	}

	
	/* -------------------------------------------- */
	/* ------- DisplayInstanceForm ---------------- */
	/* -------------------------------------------- */
	function DisplayInstanceForm($type, $id) {
	
		/* populate the fields if this is an edit */
		if ($type == "edit") {
			$sqlstring = "select * from instance where instance_id = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'i', $id);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			mysqli_stmt_close($stmt);
			$instanceid = $row['instance_id'];
			$uid = $row['instance_uid'];
			$name = $row['instance_name'];
		
			$formaction = "update";
			$formtitle = "Updating $instancename";
			$submitbuttonlabel = "Update";
		}
		else {
			$formaction = "add";
			$formtitle = "Add new instance";
			$submitbuttonlabel = "Add";
		}
		
	?>
	<div class="ui container">
		<h1 class="ui header"><?=htmlspecialchars($formtitle ?? '')?></h1>
		<div align="center">
		<table class="entrytable">
			<form method="post" action="admininstances.php">
			<input type="hidden" name="action" value="<?=$formaction?>">
			<input type="hidden" name="id" value="<?=(int)$id?>">
			<?=CSRFTokenField()?>
			<tr>
				<td colspan="2" align="center">
					<b><?=htmlspecialchars($formtitle ?? '')?></b>
				</td>
			</tr>
			<tr>
				<td>Name</td>
				<td>
					<div class="ui input">
						<input type="text" name="instancename" maxlength="50" size="35" value="<?=htmlspecialchars($name ?? '', ENT_QUOTES)?>">
					</div>
				</td>
			</tr>
			<? if ($type == 'edit') { ?>
			<tr>
				<td>Instance UID</td>
				<td class="tiny"><?=htmlspecialchars(strtoupper($uid ?? ''))?></td>
			</tr>
			<tr>
				<script type="text/javascript">
				$(document).ready(function() {
					$("#allusers").click(function() {
						var checked_status = this.checked;
						$(".users").find("input[type='checkbox']").each(function() {
							this.checked = checked_status;
						});
					});
				});
				</script>
			
				<table class="ui small celled selectable grey very compact table">
					<thead>
						<tr>
							<th>Add to Instance &nbsp;</th>
							<th></th>
						</tr>
					</thead>
					<tr>
						<td valign="top"><input type="checkbox" id="allusers"></td>
						<td>Select/unselect all<br><br></td>
					</tr>
					<?
						$userids = array();
						$sqlstring = "select user_id from user_instance where instance_id = ?";
						$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
						mysqli_stmt_bind_param($stmt, 'i', $id);
						$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
						while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
							$userids[] = $row['user_id'];
						}
						mysqli_stmt_close($stmt);
						
						$sqlstring = "select * from users order by username";
						//echo "$sqlstring<br>";
						$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
						while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
							$user_id = $row['user_id'];
							$username = $row['username'];
							$user_fullname = $row['user_fullname'];
							
							$checked = "";
							if (is_array($userids)) {
								if (in_array($user_id, $userids)) {
									$checked = "checked";
								}
							}
							?>
							<tr style="color: darkblue; font-size:11pt; /*background-color: <?=$bgcolor?>*/">
								<td class="users"><input type="checkbox" name="users[]" value="<?=(int)$user_id?>" <?=$checked?>>
								<td><tt><?=htmlspecialchars($username ?? '')?></tt> - <?=htmlspecialchars($user_fullname ?? '')?></td>
							</tr>
							<?
							if ($bgcolor == "#EEFFEE") { $bgcolor = "#FFFFFF"; }
							elseif ($bgcolor == "#FFFFFF") { $bgcolor = "#EEFFEE"; }
						}
					?>
				</table>
			
			</tr>
			<? } ?>
			<tr>
				<td colspan="2" align="center">
					<input type="submit" value="<?=$submitbuttonlabel?>" class="ui primary button">
				</td>
			</tr>
			</form>
		</table>
		</div>
	</div>
	<?
	}

	/* -------------------------------------------- */
	/* ------- DisplayInstanceList ---------------- */
	/* -------------------------------------------- */
	function DisplayInstanceList() {
		ShowFlashMessage(); /* show any message from a mutating action that redirected here (PRG) */
	?>

	<div class="ui container">
		<div class="ui two column grid">
			<div class="column">
				<h1 class="ui header">Instances</h1>
			</div>
			<div class="right aligned column">
				<a href="admininstances.php?action=addform" class="ui primary button"><i class="plus icon"></i> Add instance</a>
			</div>
		</div>

	<table class="ui celled selectable grey compact table">
		<thead>
			<tr>
				<th>UID</th>
				<th>Name</th>
				<th>Owner</th>
				<th>Default</th>
			</tr>
		</thead>
		<form method="post" action="admininstances.php">
		<input type="hidden" name="action" value="setdefaultinstance">
		<?=CSRFTokenField()?>
		<tbody>
			<?
				$sqlstring = "select * from instance a left join users b on a.instance_ownerid = b.user_id order by a.instance_name";
				$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
				while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
					$id = $row['instance_id'];
					$uid = $row['instance_uid'];
					$name = $row['instance_name'];
					$owner = $row['instance_ownerid'];
					$default = $row['instance_default'];
					$ownername = $row['username'];
					
					if ($default) { $checked = "checked"; } else { $checked = ""; }
			?>
			<tr>
				<td><?=htmlspecialchars($uid ?? '')?></td>
				<td><a href="admininstances.php?action=editform&id=<?=(int)$id?>"><?=htmlspecialchars($name ?? '')?></a></td>
				<td><a href="adminusers.php?action=editform&id=<?=(int)$owner?>"><?=htmlspecialchars($ownername ?? '')?></a></td>
				<td><input type="radio" name="defaultinstanceid" value="<?=(int)$id?>" <?=$checked?>></td>
			</tr>
			<? 
				}
			?>
			<tr>
				<td colspan="4" align="right"><input type="submit" value="Set Default" class="ui primary button"></td>
			</tr>
		</tbody>
		</form>
	</table>

	<h2 class="ui header">Join requests</h2>

	<table class="ui celled selectable grey compact table">
		<thead>
			<tr>
				<th>Instance</th>
				<th>Requestor</th>
				<th></th>
				<th></th>
			</tr>
		</thead>
		<tbody>
			<?
				$sqlstring = "select * from user_instance a left join users b on a.user_id = b.user_id left join instance c on a.instance_id = c.instance_id where instance_joinrequest = 1 order by c.instance_name";
				$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
				while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
					$id = $row['userinstance_id'];
					$uid = $row['instance_uid'];
					$name = $row['instance_name'];
					$useremail = $row['user_email'];
					$userfullname = $row['user_fullname'];
					$username = $row['username'];
					
					if ($default) { $checked = "checked"; } else { $checked = ""; }
			?>
			<tr>
				<td><?=htmlspecialchars($name ?? '')?></td>
				<td><?=htmlspecialchars($userfullname ?? '')?> &lt;<?=htmlspecialchars($useremail ?? '')?>&gt;</td>
				<td><? PostActionButton("admininstances.php", array('action' => 'acceptjoin', 'userinstanceid' => (int)$id), 'Accept', 'ui small green button'); ?></td>
				<td><? PostActionButton("admininstances.php", array('action' => 'rejectjoin', 'userinstanceid' => (int)$id), 'Reject', 'ui small button', "Reject the join request from $username to $name?"); ?></td>
			</tr>
			<? 
				}
			?>
		</tbody>
	</table>
	</div>
	<?
	}
?>


<? include("footer.php") ?>
