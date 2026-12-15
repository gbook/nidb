<?
 // ------------------------------------------------------------------------------
 // NiDB v.php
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

	/* v.php is the second step of self-signup (signup.php is the first). The emailed link opens this
	   page with the key. Opening it changes nothing, so link scanners and prefetchers that open links in
	   emails can't verify anything. The person reviews their details, chooses a password, and submits
	   the form (a POST with the CSRF token and the key). That marks the users_pending row verified and
	   makes the key unusable. The person still has no account: an admin approves or rejects the signup
	   in adminusers.php, and moduleMaintenance deletes it 7 days after it was made */

	define("LEGIT_REQUEST", true);

	/* buffer output so the POST handler can redirect (Post/Redirect/GET) */
	ob_start();

	/* the session holds the CSRF token and the flash message */
	session_start();

	$nologin = true;
	require "functions.php";
	require "includes_php.php";

	/* the key is in the URL, so don't send it to other sites in a Referer header, or keep it in caches */
	header("Referrer-Policy: no-referrer");
	header("Cache-Control: no-store");

	$allowselfsignup = (($GLOBALS['cfg']['allowselfsignup'] ?? '0') == '1');
?>

<html>
	<head>
		<meta charset="utf-8">
		<link rel="icon" type="image/png" href="images/squirrel.png">
		<title>Verify email address</title>
	</head>

<body>
<link rel="stylesheet" type="text/css" href="style.css">
<br><br>
<?
	/* ----- setup variables ----- */
	$action = GetSafeAction(array("verify"));
	$a = GetVariable("a");
	if (($action == "") && ($a === "done")) { $action = "done"; }

	$k = GetVariable("k");
	$firstname = GetVariable("firstname");
	$midname = GetVariable("midname");
	$lastname = GetVariable("lastname");
	$institution = GetVariable("institution");
	$country = GetVariable("country");
	$password = GetVariable("password");
	$passwordcheck = GetVariable("password-check");

	/* ----- determine which action to take ----- */
	/* with self-signup turned off, outstanding links stop working too */
	if (!$allowselfsignup) {
		$action = "disabled";
	}
	/* the password is chosen here, so like signup.php this needs HTTPS (or localhost) */
	elseif ((!IsSecureRequest()) && ($action != 'done')) {
		$action = "https";
	}

	switch ($action) {
		case 'https':
			?>
			<div align="center">
			<br><br>
			<b>This page must be opened over HTTPS</b><br><br>
			Open the link with https:// instead of http://, or contact the site administrator.
			</div>
			<?
			break;
		case 'disabled':
			DisplayFail();
			break;
		case 'verify':
			$msg = VerifySignup($k, $firstname, $midname, $lastname, $institution, $country, $password, $passwordcheck);
			if ($msg != "") {
				DisplayVerifyForm($k, $msg, array('user_firstname' => $firstname, 'user_midname' => $midname, 'user_lastname' => $lastname, 'user_institution' => $institution, 'user_country' => $country));
			}
			else {
				$_SESSION['flash'] = "<b>Thank you for verifying your email address</b><br><br>An administrator will now review your signup. You will be able to <a href=\"login.php\">log in</a> once it is approved.";
				RedirectTo("v.php?a=done");
			}
			break;
		case 'done':
			DisplayDone();
			break;
		default:
			DisplayVerifyForm($k, "");
	}


	/* -------------------------------------------- */
	/* ------- DisplayDone ------------------------ */
	/* -------------------------------------------- */
	function DisplayDone() {
		?>
		<div align="center">
		<br><br>
		<? ShowFlashMessage(); ?>
		<br><br>
		<a href="login.php">Go to the login page</a>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- DisplayFail ------------------------ */
	/* -------------------------------------------- */
	/* the same page for every kind of bad link (malformed, unknown, used, expired, signup turned off) */
	function DisplayFail() {
		?>
		<div align="center">
		<br><br>
		<b>This link is not valid</b><br><br>
		It may have expired (links last 24 hours) or already been used.<br><br>
		<a href="login.php">Go to the login page</a>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- GetPendingSignup ------------------- */
	/* -------------------------------------------- */
	/* returns the users_pending row that key $k belongs to, or null if the key is malformed, unknown,
	   already used, expired, or the signup is more than 7 days old. Only the key's SHA-256 is stored */
	function GetPendingSignup($k) {
		if ((!is_string($k)) || (!preg_match('/^[0-9a-f]{64}$/', $k))) {
			return null;
		}
		$keyhash = hash('sha256', $k);

		$sqlstring = "select user_id, user_email, user_firstname, user_midname, user_lastname, user_institution, user_country from users_pending where emailkey = ? and email_verified = 0 and key_expires > now() and signupdate >= date_sub(now(), interval 7 day)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $keyhash);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, ['[key]']);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);

		return $row ? $row : null;
	}


	/* -------------------------------------------- */
	/* ------- DisplayVerifyForm ------------------ */
	/* -------------------------------------------- */
	/* shows the details from the signup for the owner of the address to check and correct, and asks for
	   a password. $values (after a failed submit) replaces the stored details so the person's edits are
	   kept. Changes nothing */
	function DisplayVerifyForm($k, $msg, $values = null) {
		$row = GetPendingSignup($k);
		if (!$row) {
			DisplayFail();
			return;
		}
		if (is_array($values)) {
			foreach ($values as $key => $value) {
				$row[$key] = trim((string)($value ?? ''));
			}
		}
		?>
			<form method="post" action="v.php">
			<input type="hidden" name="action" value="verify">
			<input type="hidden" name="k" value="<?=htmlspecialchars($k)?>">
			<?=CSRFTokenField()?>

			<div align="center">
			<table cellpadding="5" class="editor" style="border: 1px solid #ccc">
				<tr>
					<td colspan="2" align="center" style="background-color: #3B5998; color: white; font-weight: bold; border-radius:5px">
						Finish signing up
					</td>
				</tr>
				<tr>
					<td colspan="2" align="center" style="font-size:10pt; color: #444">
						Check your details, correct anything that is wrong, and choose a password.<br>
						If you did not ask to sign up, close this page. Nothing is created unless you submit this form.
						<? if ($msg != "") { ?><br><br><b style="color: red"><?=htmlspecialchars($msg)?></b><? } ?>
					</td>
				</tr>
				<tr>
					<td class="label">Email</td>
					<td><?=htmlspecialchars($row['user_email'] ?? '')?></td>
				</tr>
				<tr>
					<td class="label">Name</td>
					<td>
						<input type="text" name="firstname" maxlength="50" required value="<?=htmlspecialchars($row['user_firstname'] ?? '')?>" placeholder="First">&nbsp;<input type="text" name="midname" maxlength="50" style="width:60px" value="<?=htmlspecialchars($row['user_midname'] ?? '')?>" placeholder="Middle">&nbsp;<input type="text" name="lastname" maxlength="50" required value="<?=htmlspecialchars($row['user_lastname'] ?? '')?>" placeholder="Last">
					</td>
				</tr>
				<tr>
					<td class="label">Institution</td>
					<td><input type="text" name="institution" maxlength="100" size="50" required value="<?=htmlspecialchars($row['user_institution'] ?? '')?>"></td>
				</tr>
				<tr>
					<td class="label">Country</td>
					<td>
						<select name="country" required>
						<option value="">Select a country...</option>
						<? foreach (GetCountryList() as $code => $name) { ?>
						<option value="<?=htmlspecialchars($code)?>" <? if ($code === (string)($row['user_country'] ?? '')) { echo "selected"; } ?>><?=htmlspecialchars($name)?></option>
						<? } ?>
						</select>
					</td>
				</tr>
				<tr>
					<td class="label">Password</td>
					<td><input type="password" name="password" maxlength="50" pattern=".{8,50}" required autofocus autocomplete="new-password"> <span class="tiny">8 to 50 characters</span></td>
				</tr>
				<tr>
					<td class="label">Re-enter password</td>
					<td><input type="password" name="password-check" maxlength="50" required autocomplete="new-password"></td>
				</tr>
				<tr>
					<td colspan="2" align="center"><input type="submit" value="Verify and finish signing up" class="ui primary button"></td>
				</tr>
			</table>
			</div>
			</form>
		<?
	}


	/* -------------------------------------------- */
	/* ------- VerifySignup ----------------------- */
	/* -------------------------------------------- */
	/* marks the pending signup verified, with the confirmed details and the chosen password, and clears
	   the key in the same statement so it works only once. Returns "" on success, or an error message
	   to show with the form */
	function VerifySignup($k, $firstname, $midname, $lastname, $institution, $country, $password, $passwordcheck) {
		$firstname = trim((string)($firstname ?? ''));
		$midname = trim((string)($midname ?? ''));
		$lastname = trim((string)($lastname ?? ''));
		$institution = trim((string)($institution ?? ''));
		$country = trim((string)($country ?? ''));
		$password = (string)($password ?? '');
		$passwordcheck = (string)($passwordcheck ?? '');

		$row = GetPendingSignup($k);
		if (!$row) {
			return "This link is not valid. It may have expired or already been used.";
		}
		$userpendingid = (int)$row['user_id'];
		$email = (string)$row['user_email'];

		$err = CheckSignupDetails($firstname, $midname, $lastname, $institution, $country);
		if ($err != "") {
			return $err;
		}
		/* the login form accepts up to 50 characters */
		if ((strlen($password) < 8) || (strlen($password) > 50)) {
			return "Password must be 8 to 50 characters";
		}
		if ($password !== $passwordcheck) {
			return "Passwords do not match";
		}

		/* the address may have become an account another way since the signup (e.g. made by an admin).
		   Then the signup is dropped; the owner can use password reset on the existing account */
		$sqlstring = "select count(*) 'count' from users where username = ? or user_email = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ss', $email, $email);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$email, $email]);
		$existing = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		if ((int)$existing['count'] > 0) {
			$sqlstring = "delete from users_pending where user_id = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'i', $userpendingid);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$userpendingid]);
			mysqli_stmt_close($stmt);
			return "An account with this email address already exists. Use the password reset on the login page if you can't log in.";
		}

		$fullname = trim(preg_replace('/\s+/', ' ', "$firstname $midname $lastname"));

		/* sha1 to match login.php (moving to password_hash is N109). The conditions repeat the key checks,
		   so a key used twice at the same time only verifies once */
		$keyhash = hash('sha256', $k);
		$sqlstring = "update users_pending set user_firstname = ?, user_midname = ?, user_lastname = ?, user_fullname = ?, user_institution = ?, user_country = ?, password = sha1(?), email_verified = 1, verify_date = now(), emailkey = null, key_expires = null where user_id = ? and emailkey = ? and email_verified = 0 and key_expires > now()";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'sssssssis', $firstname, $midname, $lastname, $fullname, $institution, $country, $password, $userpendingid, $keyhash);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$firstname, $midname, $lastname, $fullname, $institution, $country, '[password]', $userpendingid, '[key]']);
		$changed = mysqli_stmt_affected_rows($stmt);
		mysqli_stmt_close($stmt);
		if ($changed < 1) {
			return "This link is not valid. It may have expired or already been used.";
		}

		$siteurl = $GLOBALS['cfg']['siteurl'] ?? '';

		$body = "<b>Your email address is verified</b><br><br>Your signup on $siteurl is waiting for an administrator to review it. You will be able to log in once it is approved. If it is not approved within 7 days, it is deleted.<br><br>If you did not do this, contact the site administrator.";
		SendEmail($email, 'Your NiDB email address is verified', $body, 0);

		/* tell the admin there is a signup to review */
		$adminemail = trim($GLOBALS['cfg']['adminemail'] ?? '');
		if ($adminemail != "") {
			$countries = GetCountryList();
			$body = "<b>A new NiDB signup is waiting for approval</b><br><br>Name: " . htmlspecialchars($fullname) . "<br>Email: " . htmlspecialchars($email) . "<br>Institution: " . htmlspecialchars($institution) . "<br>Country: " . htmlspecialchars($countries[$country] ?? $country) . "<br><br>The email address has been verified. Approve or reject the signup on the users page: $siteurl/adminusers.php<br>If it is not approved within 7 days, it is deleted.";
			SendEmail($adminemail, 'NiDB signup waiting for approval', $body, 0);
		}

		return "";
	}


ob_end_flush();

?>
