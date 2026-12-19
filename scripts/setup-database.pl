#!/usr/bin/perl -w

use strict;
use DBI;

%::config=();

load_library("../libperl/spamdam-lib.pl");
read_config_file();

open MYSQL, "|mysql -u $::config{'dbuser'} --password=$::config{'dbpass'}";
print MYSQL "create database if not exists \`$::config{'dbname'}\`\n";
close MYSQL;

my $dbh= spamdam_dbi_connect() or die "Can't open spamdam database";
my @tables = $dbh->tables();
my %tablemap;
map {$tablemap{$_}=1} @tables;
print "Original tables @tables\n";

sub add_field {
    my ($table, $field, $desc)=@_;

    if(!defined($tablemap{$table})) {
	# New table
	print "Creating table $table\n";
	$dbh->do("CREATE TABLE IF NOT EXISTS $table ($field $desc, primary key ($field))");
	$tablemap{$table}=2;
    }
    elsif ($tablemap{$table}<2){
	print "Already have table $table\n";
	$tablemap{$table} = 2;
    }	
    
    my $query=$dbh->prepare("SELECT * FROM $table WHERE 1 = 0");
    $query->execute();
    my $matched=0;
    my $names = join " ", $query->{'NAME'};
    my $fields= $query->{'NAME'};
    if (grep { $_ eq $field } @$fields) {
	print "  Already have field $table/$field\n";
	$dbh->do("ALTER TABLE $table CHANGE $field $field $desc");
    } else {
	print "  Adding field $table/$field\n";
	$dbh->do("ALTER TABLE $table ADD $field $desc");
    }
}
    
add_field("counter", "Id", "int(11) NOT NULL default '0'");
add_field("counter", "Emailnum", "int(11) NOT NULL default '0'");

add_field("email", "Id", "int(8) NOT NULL auto_increment");
add_field("email", "Userid", "int(8) NOT NULL default '0'");
add_field("email", "Active",
	  "enum('false','true','webform') NOT NULL default 'true'");
add_field("email", "Expires", "varchar(10) NOT NULL default '0000-00-00'");
add_field("email", "DispEmail", "varchar(80) NOT NULL default ''");
add_field("email", "Description", "varchar(255) NOT NULL default ''");
add_field("email", "Logging",
	  "enum('none','stats','headers','spool') NOT NULL default 'stats'");
add_field("email", "Created", "datetime");
add_field("email", "Updated", "timestamp");

add_field("rights", "Id", "int(11) NOT NULL auto_increment");
add_field("rights", "Userid", "int(11) NOT NULL default '0'");
add_field("rights", "Admin", "enum('true','false') NOT NULL default 'false'");

add_field("user", "Id", "int(8) NOT NULL auto_increment");
add_field("user", "First", "varchar(30) NOT NULL default ''");
add_field("user", "Last", "varchar(30) NOT NULL default ''");
add_field("user", "User", "varchar(25) NOT NULL default ''");
add_field("user", "Pass", "varchar(32) NOT NULL default ''");
add_field("user", "Email", "varchar(80) NOT NULL default ''");
add_field("user", "Domain", "varchar(80) NOT NULL default ''");
add_field("user", "Prefix", "varchar(20) NOT NULL default 'disp'");

add_field("flare", "Id", "int(8) NOT NULL auto_increment");
add_field("flare", "Dayno", "int(8) NOT NULL");
add_field("flare", "DaynoDispEmail", "varchar(80) NOT NULL default ''");
add_field("flare", "Cookie", "varchar(50) NOT NULL");

# Stats is special because it has a multi-column unique key.  The
# effect of this is that you can guarantee that the combination of
# DispId and Date are unique, so you won't get multiple entries.  If
# two inserts are attempted the first will succeed and the second will
# fail.  Without the special multi-column key both would succeed and
# there would be two fields which both increment for that DispId for
# that day...
# If stats weren't special, the following would create it:
# add_field("stats", "Id", "int(8) NOT NULL auto_increment");
# add_field("stats", "DispId", "int(8) NOT NULL");
# add_field("stats", "Date", "date");

# Given that it is special, handle the Id, DispId, and Date fields custom here.
if(!defined($tablemap{'stats'})) {
    # Table doesn't yet exist, create special fields and keys
    print "Creating table stats\n";
    $dbh->do("CREATE TABLE IF NOT EXISTS stats  (Id int(8) NOT NULL auto_increment, DispId int(8) NOT NULL, Date date, primary key (Id), unique key IdDate (DispId, Date))");
    $tablemap{'stats'}=2;
}
# If stats table already exists, assume that Id, DispId, and Date are 
# already ok, deal with other fields normally.
add_field("stats", "Active",
	  "enum('false','true','webform') NOT NULL default 'true'");
add_field("stats", "Counter", "int(11) NOT NULL default '1'");

# Add an entry to counter if there isn't currently an entry 
my $query = $dbh->prepare("SELECT * FROM counter where Id='1'");
$query->execute();
if($query->rows() == 0) {
    # Need to add initial counter entry
    $query = $dbh->prepare("INSERT INTO `counter` (`Id`, `Emailnum`) VALUES ('1', '1000')");
    $query->execute();
    print "  Adding initial counter entry as 1000\n";
}
else {
    my $hashref= $query->fetchrow_hashref();
    my $emailnum= $hashref->{'Emailnum'};
    print "  Already have counter entry, currently $emailnum\n";
}    

# Check to make sure there is an entry in stats for each email.  This
# is because the query that shows the emails also totals the stats and
# this fails if there are no entries.
my %statmap;

my $statquery = $dbh->prepare("select DispId, sum(Counter) as Count from stats group by DispId");
$statquery->execute();

while(my $hashref= $statquery->fetchrow_hashref()) {
    $statmap{$hashref->{'DispId'}}=$hashref->{'Count'};
}

# Iterate over existing emails and make sure there is an entry in 
# statmap for each.  For any where there isn't, add one for today for zero.
print "Checking stats entries exist for each email\n";

$query = $dbh->prepare("SELECT * FROM email");
$query->execute();

my $addquery = $dbh->prepare("INSERT INTO `stats` (`DispId`, `Date`, `Active`, `Counter`) VALUES (?, now(), ?, 0)");
if($query->rows() > 0) {
    while(my $hashref= $query->fetchrow_hashref()) {
	my $id = $hashref->{'Id'};
	my $email = $hashref->{'DispEmail'};

	if(!defined($statmap{$id})) {
	    # Nothing yet, create a zero entry for this email id
	    print "  Adding entry for $email\n", 
	    $addquery->execute($id, $hashref->{'Active'});
	}
	else {
	    print "  Already have entry for $email, ", $statmap{$id}, 
	    " hits so far\n";
	}	    
    }
}

print "Modifying empty creation dates to be today\n";
$query = $dbh->prepare("UPDATE `email` SET `Created`=now() where `Created` is NULL");
$query->execute();
print "  Changed ", $query->rows(), " entries from NULL to today\n";


#############################################################################

sub load_library {
    # Version 0.01
    my ($libname)=@_;
    my $exepath= ll_follow_symlinks(ll_get_full_executable_path());
    my $libfullname= ll_filename_construct(ll_filename_directory($exepath), 
					   $libname);
    require $libfullname;

    # from filename_utils.pl
    sub ll_follow_symlinks {
	my ($filename)=@_;
	while (1) {
	    my $link= readlink($filename);
	    if (defined($link)) {
		$filename= ll_filename_simplify(
						ll_filename_construct(ll_filename_directory($filename),
								      $link));
	    } else {
		return $filename;
	    }
	}
    }


    # from filename_utils.pl
    # works best if neither current directory nor PATH have been changed
    sub ll_get_full_executable_path {
	my $test;
	if ($0 =~ /\//) {
	    $test= ll_make_absolute($0);
	    if (-x $test) {
		return $test;
	    }
	}
	foreach my $dir (split(/:/,$ENV{'PATH'})) {
	    $test= ll_make_absolute(ll_filename_construct($dir, $0));
	    if (-x $test) {
		return $test;
	    }
	}
	return $0;
    }
    # from filename_utils.pl
    sub ll_make_absolute {
	my ($filename)=@_;
	if (!($filename =~ /^\//)) {
	    # Filename does not start with slash, so prepend current dir
	    $filename = ll_get_cwd() . "/" . $filename;
	}
	return ll_filename_simplify($filename);
    }

    # from filename_utils.pl
    sub ll_get_cwd {
	my $ret= `pwd`;
	chomp $ret;
	return $ret;
    }

    # from filename_utils.pl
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
	    if ($dir eq '.' && ($absolute || scalar(@orig) > 1)) {
		# skip
	    } elsif ($dir eq '..' && @new) {
		pop @new;
	    } else {
		push @new, $dir;
	    }
	}
	my $new='';
	foreach my $dir (@new) {
	    if ($new ne '' || $absolute) {
		$new .= '/';
	    }
	    $new .= $dir;
	}
	
	return $new;
    }

    # from filename_utils.pl
    sub ll_filename_directory {
	my ($path)=@_;
	if ($path =~ /(.+)\/([^\/]+)$/) {
	    return $1;
	}
	return "";
    }

    # from filename_utils.pl
    sub ll_filename_construct {
	my ($dir, $file)=@_;
	if ($file =~ /^\//) {
	    # if $file starts with /, return it
	    return $file;
	} else {
	    # remove trailing / from $dir
	    $dir =~ s/\/$//;
	    return $dir . "/" . $file;
	}
    }
}
