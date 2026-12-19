#!/usr/bin/perl -w

use IO::Handle;
use IO::Socket;
use strict;

my $verbose=0;

load_library("libperl/spamdam-lib.pl");

my $basepath= find_spamdam_base_path();
my $config_filename= find_spamdam_config_path();

##################################################


print << 'EOF';

****************************************************************************
Before running this script, you should place the spamdam directory somewhere
permanent, like /usr/local/spamdam/spamdam-versionnumber
****************************************************************************

EOF

print << "EOF";
You are running configure.pl from '$basepath'.

The configuration file for this installation is:
   '$config_filename'.

EOF

print << "EOF";

To support upgrading versions of spamdam in place, typically a symlink is
installed, such as:
/usr/local/spamdam/spamdam-default -> /usr/local/spamdam/spamdam-versionnumber

EOF

#
# Install defaults for config values
#
# These will be overwritten by any existing config file
#

$::config{'aliasfile'}="/etc/spamdam/spamdam-aliases";
$::config{'dbname'}="spamdam";
$::config{'dbuser'}="root";
$::config{'dbhost'}="localhost";
$::config{'dbport'}="3306";
$::config{'aliasusername'}="spamdam";
my $hostname=`hostname -f`;
chomp $hostname;
$::config{'aliasmodcmd'}="sudo $basepath/scripts/spamdam-update-aliases.pl";
$::config{'rooturl'}="http://$hostname/spamdam";
$::config{'adminemail'}="root";
$::config{'senderemail'}="noreply\@$hostname";
$::config{'logdir'}="/var/log/spamdam";
$::config{'smrsh'}="/etc/smrsh/smrsh-mailfilt";

if (-e $config_filename) {
    print "Configuration file already exists, loading values.\n";
    print "\n";
    read_config_file($config_filename);
} else {
    print "Configuration file does not yet exist, loading default values.\n";
    print "(If you have a previous installation of SpamDam, you may want\n";
    print "to copy the configuration file from it and restart configure.pl)\n";
    print "\n";
}

print "######################################################################\n";

prompt_user("Administrator's email address", 'adminemail');

print << 'EOF';

SpamDam's 'webform' feature allows selected incoming email addresses to
be partly disabled.  Sending mail to a partially-disabled account will
result in an automatic reply giving the sender a way to get a short personal
message through via the web.

You need to select a return address for this autoreply feature.  This
email address should not be a real account, since the automatic
replies will be sent to lots of spammers.  However, the email address
needs to contain a valid hostname.

EOF

prompt_user("Sender email address for webform URL mail", 'senderemail');

print "######################################################################\n";

my $mta_host= 'localhost';
my $mta= check_mta($mta_host);

print << 'EOF';

SpamDam interacts with your mail transport agent by adding entries
in a sendmail-style 'aliases' file.  Typically this file is located at
/etc/spamdam/spamdam-aliases.

You will need to configure your MTA to read this file in addition to any
other aliases files which might already be read (typically '/etc/aliases').
For RedHat 8.0, you can change a line in /etc/mail/sendmail.mc from:
OLD: define(`ALIAS_FILE', `/etc/aliases')dnl
NEW: define(`ALIAS_FILE', `/etc/aliases,/etc/spamdam/spamdam-aliases')dnl
and then restart the mail daemon:
service sendmail restart

EOF
#`

prompt_user("Full pathname for aliases file", 'aliasfile');
	    
my $alias_dir= filename_directory($::config{'aliasfile'});
if (!(-e $alias_dir)) {
    print "Creating alias directory\n";
    system_print("mkdir $alias_dir");
}
if (!(-e $::config{'aliasfile'})) {
    print "Creating alias file\n";
    system_print("touch $::config{'aliasfile'}");
}

if(!($alias_dir =~ /\/afs/)) {
    system_print("chmod og-rw $alias_dir $::config{'aliasfile'}");
}

print "######################################################################\n";

print << 'EOF';

You should symlink scripts/spamdam-mail-filter.pl into /etc/smrsh, typically
this would be /etc/smrsh/smrsh-mailfilt.

However, you can customize this if you want to be able to test an
alternate version of spamdam while a stable version is active.

EOF

prompt_user("Path of smrsh link to mailfilt", 'smrsh');

print "\nRemember to install the symlink:\n  ln -s /usr/local/spamdam/spamdam-default/scripts/spamdam-mail-filter.pl $::config{'smrsh'}\n\n";

enter_to_continue();

print "######################################################################\n";

print << 'EOF';

PHP, running as the same UID as your web server, will need to run 
scripts/spamdam-update-aliases.pl, which would typically require root privilege.
Currently, spamdam requires 'sudo' to be configured to allow this.

Please install 'sudo' and add a line to /etc/sudoers similar to this:

apache ALL= NOPASSWD: /usr/local/spamdam/spamdam-default/scripts/spamdam-update-aliases.pl

If you need behavior different than this default you can specify a
different shell command to be executed to update the mail aliases file.

EOF

prompt_user("Command to update mail aliases\n  ", 'aliasmodcmd');

print "######################################################################\n";

print << 'EOF';

You need php to be installed and integrated with your web server.
You also need to have mysql installed.

EOF

prompt_user("Hostname for accessing MySQL for spamdam", 'dbhost');
prompt_user("Port for accessing MySQL for spamdam", 'dbport');
prompt_user("Username for mysql access", 'dbuser');
prompt_user("Password for mysql access", 'dbpass');
prompt_user("Database name for spamdam", 'dbname');

print "######################################################################\n";

print "######################################################################\n";

print << 'EOF';

SpamDam needs to make its 'web' directory accessible to Apache.
Under RedHat, you would do something like this:
ln -s /usr/local/spamdam/spamdam-default/web /var/www/spamdam

EOF

print << 'EOF';

By which URL may the spamdam 'web' directory be reached on your web server?

EOF

prompt_user("Root URL for spamdam access (no trailing /)\n  ", 'rooturl');


print "######################################################################\n";
prompt_user("Spamdam logging directory (no trailing /)\n  ", 'logdir');

if (!(-e $::config{'logdir'})) {
    print "Creating logging directory\n";
    system_print("mkdir $::config{'logdir'}");
    # TODO: What should the permissions be on this?  Mailer needs to write, 
    # web server needs to read.  For now assume mailer is root and configure
    # is also run by root.
    system_print("chmod og+r $::config{'logdir'}");
}

print "######################################################################\n";
print << 'EOF';

Done with configuration

EOF

print "Writing out config file\n";
write_config_file($config_filename);

print "######################################################################\n";
print << 'EOF';

Attempting to create or update spamdam database.  This should not damage
an existing database.

EOF
enter_to_continue();

system_print("$basepath/scripts/setup-database.pl");

print "######################################################################\n";
print << 'EOF';

In order to add users, you need to have at least one administrative
account.  Would you like to create such an account now?

EOF

if(ask_user("Create administrative account?", "y") eq "y") {
    use DBI;
    my $dbh= spamdam_dbi_connect();
    if (!$dbh) {
	print "** Database connectfailed, cannot create account now\n";
    }
    else {
	my $acctname = ask_user("Account email:   ", $::config{'adminemail'});
	my $username = (split /@/, $::config{'adminemail'})[0];
	my $passwd = "";
	
        $username = ask_user("Account username:", $username);

	do {
	    $passwd = ask_user("Initial password:", "");
	    if ($passwd eq "") {
		print "*** Non-empty password required\n";
	    }
	} while($passwd eq "");
	
	my $md5passwd = md5($passwd);

	# Check if already exists
	my $query= 'SELECT * FROM user WHERE Email = ?';
	my $cursor= $dbh->prepare($query);
	$cursor->execute($acctname);
	my $nrows= $cursor->rows();
	if($nrows == 0) {
	    $query = "INSERT INTO `user` (`First`, `Last`, `User`, `Pass`, `Email`, `Domain`, `Prefix`) VALUES ('', '', ?, ?, ?, '', '')";
	    $cursor = $dbh->prepare($query);
	    $cursor->execute($username, $md5passwd, $acctname);
	    print "Created account '$acctname' with initial password '$passwd'.\n";
	}
	else {
	    print "** Account already exists, not modifying\n\n";
	}
	# Get the Userid for this account
	$query= 'SELECT * FROM user WHERE Email = ? Limit 1';
	$cursor= $dbh->prepare($query);
	$cursor->execute($acctname);
	my $userid;		# User ID, need for setting rights
	if($cursor->rows() == 1) {
	    my $hashref= $cursor->fetchrow_hashref();
	    $userid= $hashref->{'Id'};

	    # Lookup in rights database
	    $query= 'SELECT * FROM rights WHERE Userid = ? Limit 1';
	    $cursor= $dbh->prepare($query);
	    $cursor->execute($userid);
	    if($cursor->rows() == 0) {
		# Not in table, add it
		$query = "INSERT INTO `rights` (`Userid`, `Admin`) VALUES (?, 'true')";
		$cursor= $dbh->prepare($query);
		$cursor->execute($userid);
	    }
	    else {
		# In table, set to admin if not already
		$query = "UPDATE `rights` SET `Admin` = 'true' WHERE `Userid` = ? Limit 1";
		$cursor= $dbh->prepare($query);
		$cursor->execute($userid);
	    }
	}
	else {
	    print "** Error, could not create account\n";
	}
	my $rooturl = $::config{'rooturl'};
	print "Login at $rooturl/index.php\n";
	print "as $acctname and setup the rest of account fields by \n";
	print "clicking on 'Change Profile', and add additional users\n";
	print "by clicking on 'Add User'\n\n";
    }
}

print "SpamDam setup complete!  Don't forget to manually create the symlinks,\n";
print "modify sendmail.mc, and configure sudo to complete the installation.\n\n";


sub system_print {
    my ($cmd)=@_;
    print "$cmd\n";
    system($cmd) == 0 or die "Error executing system($cmd)";
}

sub enter_to_continue {
    STDOUT->autoflush(1);
    print "Press enter to continue.. ";
    my $response=<STDIN>;
    print "\n\n";
    return;
}
sub prompt_user {
    STDOUT->autoflush(1);
    my ($prompt, $field) = @_;
    if (!$::config{$field}) { $::config{$field}='';}
    print "$prompt [$::config{$field}]: ";
    my $response= <STDIN>;
    $response= trim_whitespace($response);
    if ($response eq '') {
	print "Leaving '$field' with default '$::config{$field}'\n";
    } else {
	print "Setting '$field' to '$response'\n";
	$::config{$field}= $response;
    }
}

sub ask_user {
    STDOUT->autoflush(1);
    my ($prompt, $default) = @_;
    print "$prompt [$default]: ";
    my $response= <STDIN>;
    $response= trim_whitespace($response);
    if ($response eq '') {
	return($default);
    } else {
	return($response);
    }
}

sub check_mta {
    my ($host)=@_;
    print "Trying to discover mail transport agent at $host, port 25\n";

    my $socket = IO::Socket::INET->new(PeerAddr => $host,
				       PeerPort => 25,
				       Proto    => "tcp",
				       Type     => SOCK_STREAM);
    if ($socket) {

	while (<$socket>) {
	    if ($verbose) { print $_; }
	    chomp;
	    if (/^220\s/) {
		s/[\r\n]//;
		print "MTA replies with '$_'\n";
		my $mta_agent= (split())[3];
		print "MTA agent name appears to be: '$mta_agent'\n";
		close($socket);
		return $mta_agent;
	    }
	}
	close($socket);
    }
    print "Couldn't connect to MTA agent at $host, port 25\n";
    return "";
}

#############################################################################

sub load_library {
    # Version 0.02
    my ($libname)=@_;
    my $exepath= ll_follow_symlinks(ll_get_full_executable_path());
    my $libfullname= ll_filename_construct(ll_filename_directory($exepath), 
					   $libname);
    require $libfullname;

    sub ll_follow_symlinks {
	my ($filename)=@_;
	while (1) {
	    my $link= readlink($filename);
	    if (defined($link)) {
		$filename= ll_filename_simplify(ll_filename_construct(
		       ll_filename_directory($filename), $link));
	    } else {return $filename;}
	}
    }
    sub ll_get_full_executable_path {
	my $test;
	if ($0 =~ /\//) {
	    $test= ll_make_absolute($0);
	    if (-x $test) {return $test;}
	}
	foreach my $dir (split(/:/,$ENV{'PATH'})) {
	    $test= ll_make_absolute(ll_filename_construct($dir, $0));
	    if (-x $test) {return $test;}
	}
	return $0;
    }
    sub ll_make_absolute {
	my ($filename)=@_;
	if (!($filename =~ /^\//)) {
	    # Filename does not start with slash, so prepend current dir
	    $filename = ll_get_cwd() . "/" . $filename;
	}
	return ll_filename_simplify($filename);
    }
    sub ll_get_cwd { my $ret= `pwd`; chomp $ret; return $ret; }
    sub ll_filename_simplify {
	my ($filename)=@_;
	my $absolute= 0;
	# Remove leading / if any
	if ($filename =~ /^\//) {
	    $filename =~ s<^/><>;
	    # Leading /, so label this as an absolute path
	    $absolute= 1;
	}
	# Remove trailing / if any
	$filename =~ s</$><>;
	my @orig= split /\//, $filename;
	my @new;
	foreach my $dir (@orig) {
	    if ($dir eq '.' && ($absolute || scalar(@orig) > 1)) {}
	    elsif ($dir eq '..' && @new) {pop @new;} 
	    else {push @new, $dir;}
	}
	my $new='';
	foreach my $dir (@new) {
	    if ($new ne '' || $absolute) {$new .= '/';}
	    $new .= $dir;
	}
	return $new;
    }
    sub ll_filename_directory {
	my ($path)=@_;
	if ($path =~ /(.+)\/([^\/]+)$/) {return $1;}
	return "";
    }
    sub ll_filename_construct {
	my ($dir, $file)=@_;
	if ($file =~ /^\//) { return $file; } # if $file starts with /, return it
	else { # remove trailing / from $dir
	    $dir =~ s/\/$//;
	    return $dir . "/" . $file;
	}
    }
}
