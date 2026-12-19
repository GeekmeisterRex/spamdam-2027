#!/usr/bin/perl -w

use strict;
use MIME::Base64;
use DBI;

load_library("../libperl/spamdam-lib.pl");
read_config_file();

my $maintainer_email_addr = $::config{'adminemail'};
my $reply_email_addr = $::config{'senderemail'};
my $webroot= $::config{'rooturl'};

my $test=0;
my $to="";
my $spool="";
my $debug=0;
my $errors="";

# Create a datestamp for logging
my $datestamp = `date`;
chomp $datestamp;

foreach my $arg (@ARGV) {
    if ($arg eq "-test") {
	$test= 1;
    }
    elsif ($arg =~ /^-/) {
	usage();
    }
    elsif ($to eq "") {
	$to= $arg;
    }
    elsif ($spool eq "") {
	$spool= $arg;
    }
    else {
	usage();
    }
}

undef $/;
my $message=<STDIN>;
$message =~ s/\r//g;

my $dbh= spamdam_dbi_connect();

if (!$dbh) {
    mailfilt_error("Can't connect to spamdam database");
}


my $query= "SELECT email.Id, email.Userid, email.Expires, email.Description, email.Active, email.Logging, email.Created, DATE_FORMAT(email.Updated, '%m/%d/%Y %T') as Updated, user.User FROM email,user WHERE email.DispEmail = ? AND email.Userid=user.Id";
my $cursor= $dbh->prepare($query);
$cursor->execute($to);

my $nrows= $cursor->rows();

my $userid;
my $dispid;
my $expires;
my $active;
my $description="";
my $username;
my $created;
my $updated;
my $logging;

if ($nrows == 0) {
    mailfilt_error("Didn't find email address '$to' in database");
} else {
    if ($nrows > 1) {
	mailfilt_error("Found multiple ($nrows) email addresses '$to' in database, using first.");
    }
    my $hashref= $cursor->fetchrow_hashref();
    $userid= $hashref->{'Userid'};
    $dispid= $hashref->{'Id'};
    $expires= $hashref->{'Expires'};
    $description= $hashref->{'Description'};
    $active= $hashref->{'Active'};
    $username= $hashref->{'User'};
    $created= $hashref->{'Created'};
    $updated= $hashref->{'Updated'};
    $logging= $hashref->{'Logging'};

    # Try to increment count in stats for this disposable email ID for today.
    # If there's already an entry it will affect zero rows and we'll know 
    # to insert an entry
    $query = "UPDATE stats SET Counter=Counter+1, Active=? WHERE DispId=? AND Date=now()";
    $cursor= $dbh->prepare($query);
    $cursor->execute($active, $dispid);
    if($cursor->rows() == 0) {
	# Need to create the entry, counter defaults to 1 so we don't need 
	# to specify that.  If there is a race condition this will fail, but 
	# at least there won't be duplicate rows...
	$query = "INSERT INTO stats (DispId, Date, Active) VALUES (?, now(), ?)";
	$cursor= $dbh->prepare($query);
	$cursor->execute($dispid, $active);
    }
}
$cursor->finish();

if ($active eq 'false') {
    # Not letting this address through, | bitbucket...
    mailfilt_log("Bitbucket, address inactive");
    print STDERR "Bitbucket, address inactive";
    exit -1;
}
if ($active eq 'webform') {
    # Reply to the message, if appropriate
    my ($body, @headers)= split_message($message);
    my $reply_addr= (grep(/^Reply-to:/i, @headers),"")[0];
    if ($reply_addr eq "") {
	$reply_addr= (grep(/^From:/i, @headers),"")[0];
    }
    if ($reply_addr eq "") {
	mailfilt_log("Bitbucket, webform missing reply address");
	exit 0;
    }
    my $description= join "\n", grep(/^(From|Subject|To|Date):/i, @headers);

    my $cookie= spamdam_get_current_cookie($to);
    my $webform_url= "$webroot/sendflare.php?c=$cookie";

    open SENDMAIL, "|/usr/sbin/sendmail '$reply_addr'";
    print SENDMAIL << "EOF";
From: $reply_email_addr
To: $reply_addr
Subject: Returned mail (automatic reply courtesy of SpamDam)

We're sorry.  The email address $to has been 
disabled due to excessive spam, so the following email you sent has 
not been delivered:

$description

If you have a more recent address for this user, please use it.

Otherwise, if you need to get a short message through, you may enter it at 
$webform_url
and it will be forwarded to the user's most recent email address.
This URL is only valid for seven days.

Sorry for the inconvenience.

EOF
    close SENDMAIL;
    mailfilt_log("Webform reply sent to $reply_addr");
    exit 0;
}

if ($spool eq "" && !$test) {
    mailfilt_error("ERROR: Spool not set. to='$to'.  Sending to administrator.<br>\n");
    $spool = $maintainer_email_addr;
}

if ($test) {
    open SENDMAIL, "|cat";
    print SENDMAIL "/usr/sbin/sendmail '$spool'\n";
} else {
    open SENDMAIL, "|/usr/sbin/sendmail '$spool'";
}
    
my $html_addendum= "<br><hr>${errors}Sent to <b>$to</b>";
my $text_addendum= "\n------------------------\n${errors}Sent to $to";

if ($userid) {
    my $editurl= "$webroot/editemail.php?fid=$dispid";
    $html_addendum .= " <a href=\"$editurl\">[Edit forwarding]</a>";
    $text_addendum .= "\nEdit forwarding: $editurl";
}

$html_addendum .= "<br>\n";
$text_addendum .= "\n";

$html_addendum .= "Description: $description\n";
$text_addendum .= "Description: $description\n";
my $shortened_to= $to;
$shortened_to =~ s/(@[^\.]+)\..*/$1/;
my $subj_prepend = "[SD:$shortened_to]";

$message= append_to_message($message, 
			    $text_addendum, $html_addendum, $subj_prepend);

if ($debug) {
    print STDERR "===============================================\n";
}

print SENDMAIL $message, "\n";
mailfilt_log("Sent on to $spool");

sub split_message {
    my ($message)=@_;
    my @tmp= split(/\n\s*\n/, $message, 2);
    if (scalar(@tmp) == 2) {
	my $headers= $tmp[0];
	my $body= $tmp[1];
	my @headers= split(/\n(?!\s)/, $headers);
	if ($debug) {
	    print STDERR "SPLIT_MESSAGE:\n";
	    print STDERR "HEADERS: '@headers'\n";
	    print STDERR "BODY: '$body'\n";
	}
	return ($body, @headers);
    }
    else {
	if ($debug) {
	    print STDERR "Can't find message headers\n";
	}
	return ($message);
    }
}

sub reassemble_message {
    my ($body, @headers)= @_;
    if (!scalar(@headers)) {
	return $body;
    }
    return join("\n", @headers) . "\n\n" . $body;
}

sub split_mime {
    my ($body, $boundary)= @_;
    if ($debug) {
	print STDERR "Splitting mime on '$boundary'\n";
	print STDERR "Body is '$body'\n";
    }
    $boundary= quotemeta($boundary);
    #my @sections= split(/\Q${boundary}\E-*\n/s, $body);
    my @sections= split(/(?<=\n)(?=-*${boundary}-*[\t ]*\n)/xs, "\n" . $body);
    if ($debug) {
	print STDERR "Split returned ", scalar(@sections), " items\n";
    }
    return @sections;
}

sub reassemble_mime {
    my (@sections)= @_;
    return join('', @sections);
}
    
sub append_to_message {
    my ($message, $text_msg, $html_msg, $subject_prepend)=@_;
    my ($body, @headers)= split_message($message);
    my $content_disposition= (grep(/^Content-Disposition:/i, @headers),"")[0];
    # Don't change attachments
    if ($content_disposition =~ /^Content-Disposition:\s*attachment\s*;/i) {
	return $message;
    }
    if ($subject_prepend ne '') {
	for (my $i= 0; $i < scalar(@headers); $i++) {
	    if ($headers[$i] =~ /^Subject:(.*)/si) {
		$headers[$i] = "Subject: $subject_prepend $1";
		last;
	    }
	}
    }

    my $content_type= (grep(/^Content-Type:/i, @headers),"")[0];
    my $content_encoding= (grep(/^Content-Transfer-Encoding:/i, @headers),"")[0];
    my $typename;
    if ($content_type =~ /^Content-Type:\s*([^;\s]+)/i) {
	$typename= $1;
    } else {
	$typename= "text/plain";
    }
    if ($debug) {
	print STDERR "append_to_message: content type is $content_type ($typename)\n";
	print STDERR "&&&&&&&&&&&&&& content_encoding: '$content_encoding'\n";
    }
    
    if ($content_encoding =~ /^Content-Transfer-Encoding:\s*base64\s*$/i) {
	$body= decode_base64($body);
    }
    if ($typename =~ /^text\/html$/i) {
	if ($content_encoding =~ /^Content-Transfer-Encoding:\s*quoted-printable\s*$/i) {
	    $html_msg =~ s/\=/\=3D/g;
	}
	my $deleted_html= ($body =~ s/(.*)\<\s*\/\s*html\s*\>/$1/i);
	my $deleted_body= ($body =~ s/(.*)\<\s*\/\s*body\s*\>/$1/i);
	$body .= $html_msg . "\n";
	if ($deleted_body) { $body .= "</body>\n"; }
	if ($deleted_html) { $body .= "</html>\n"; }
    }
    if ($typename =~ /^text\/plain$/i) {
	$body .= $text_msg . "\n";
    }
    if ($content_type =~ /^Content-Type:\s*multipart\/.*boundary="([^"]+)"/is) { #"/{
	my $boundary= $1;
	my @parts= split_mime($body, $boundary);
	
	for (my $i= 0; $i< scalar(@parts); $i++) {
	    if ($parts[$i] =~ /^\s*$/s && scalar(@parts) > 1) {
		# skip
	    } else {
		$parts[$i]= append_to_message($parts[$i], $text_msg, $html_msg, '');
	    }
	}
	return reassemble_message(reassemble_mime(@parts), @headers);
    }
    if ($content_encoding =~ /^Content-Transfer-Encoding:\s*base64\s*$/i) {
	$body= encode_base64($body) . "\n\n";
    }

    return reassemble_message($body, @headers);
}

sub message_uses_gateway {
    my ($message, $gateway)= @_;
    my ($body, @headers)= split_message($message);
    $gateway= quotemeta($gateway);
    print STDERR "Grepping for 'Received: $gateway'\n";
    print STDERR "Headers @headers\n";
    if (grep(/Received:\s*from\s*${gateway}\s*/is, @headers)) {
        print STDERR "Success\n";
	return 1;
    } else {
        print STDERR "Failure\n";
	return 0;
    }
}

sub mailfilt_error {
    my ($err)=@_;
    print STDERR "ERROR: $err\n";
    $errors .= "$err<br>\n";
}

# This appends a summary log line to both the master log and the user
# log.  It uses the globals setup by the database query and args, the
# ony arg is the disposition of the message
sub mailfilt_log {
    my ($disposition)=@_;
    my $masterlog = $::config{'logdir'} . "/log";
    my $userlog = $::config{'logdir'} . "/$username.log";
    my $logentry = "$datestamp: To: $to, Disposition: $disposition";
    system("echo '$logentry' >> $masterlog");

    open LOG, ">>$userlog";
    print LOG "$logentry\n";

    if($logging eq "spool") {
	$message =~ s/\n/\n$datestamp:  \# /g;
	print LOG "$datestamp:  \# ", $message, "\n";
	print LOG "$datestamp:\n";
    }
    elsif($logging eq "headers") {
	my ($body, @headers)= split_message($message);
	foreach my $hline (@headers) {
	    $hline =~ s/\n/\n$datestamp:    /g;
	    print LOG "$datestamp:  = $hline\n";
	}
	print LOG "$datestamp:\n";
    }
    close(LOG);
}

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
