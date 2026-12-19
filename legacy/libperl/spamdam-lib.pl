sub spamdam_get_dayno {
    return int(time() / 86400);
}

sub spamdam_get_current_cookie {
    my ($disp_email) = @_;

    for (my $try= 0; $try < 2; $try++) {
	my $dbh= spamdam_dbi_connect();
	my $dayno= spamdam_get_dayno();
	my $dayno_dispemail= "$dayno,$disp_email";
	
	my $cursor= $dbh->prepare("SELECT * FROM flare WHERE DaynoDispEmail = ?");
	$cursor->execute($dayno_dispemail);
	my $nrows= $cursor->rows();
	
	if (!$nrows) {
	    my $insert= 
		$dbh->prepare("INSERT INTO flare (Dayno, DaynoDispEmail, Cookie) VALUES (?,?,?)");
	    $insert->execute($dayno, $dayno_dispemail,
			     spamdam_generate_random_cookie());
	    my $delete=
		$dbh->prepare('DELETE FROM flare WHERE Dayno < ?');
	    $delete->execute($dayno-7);
	} else {
	    my $row= $cursor->fetchrow_hashref();
	    return $row->{'Cookie'};
	}    
    }
    die "Can't write key into database";
}

sub spamdam_generate_random_cookie {
    my @cookie_chars= (2..9, 'A'..'Z', 'a'..'z');
    my $ret="";
    for (my $i= 0; $i < 30; $i++) {
	$ret .= $cookie_chars[rand(scalar(@cookie_chars))];
    }
    return $ret;
}

sub md5 {
    my ($input)=@_;
    my $tempfile="/tmp/$$.md5";
    open MD5, "| md5sum > $tempfile";
    print MD5 $input;
    close MD5;
    open MD5OUT, "<$tempfile";
    my $ret= <MD5OUT>;
    close MD5OUT;
    unlink $tempfile;
    $ret =~ s/\s.*//s;
    return $ret;
}

sub spamdam_dbi_connect {
    my $database_uri= "DBI:mysql:$::config{'dbname'}:host=$::config{'dbhost'}:port=$::config{'dbport'}";
    # print "Database $database_uri\n";
    return DBI->connect($database_uri,
			$::config{'dbuser'},
			$::config{'dbpass'});
}

sub find_spamdam_base_path {
    my $basepath= filename_directory(follow_symlinks(get_full_executable_path()));
    if (filename_sans_directory($basepath) eq "scripts" ||
	filename_sans_directory($basepath) eq "libperl") {
	$basepath= filename_directory($basepath);
    }
    return $basepath;
}

sub find_spamdam_config_path {
    return find_spamdam_base_path() . "/spamdam.config";
}

sub read_config_file {
    my ($filename)=@_;
    if (!defined($filename)) {
	$filename= find_spamdam_config_path();
    }
    open CONFIG, "<$filename" 
	or die "Can't open config file '$filename' for reading";

    while (<CONFIG>) {
	s/[\r\n]//g;
	if (/^\s*#/) { 
            # comment, skip
	} elsif (/^\s*([^\s:]+):\s*(.*)$/) {
	    $::config{$1}= $2;
	} else {
	    die "Can't understand config file line '$_'\n";
	}
    }
}

sub write_config_file {
    my ($filename)=@_;
    if (!defined($filename)) {
	$filename= find_spamdam_config_path();
    }
    open CONFIG, ">$filename.tmp" 
	or die "Can't open file '$filename.tmp' for writing";

    foreach my $key (sort keys %config) {
	print CONFIG "$key: $::config{$key}\n";
    }
    close CONFIG;
    rename "$filename.tmp", $filename 
	or die "Can't replace '$filename' with '$filename.tmp'";
}

sub trim_whitespace {
    my ($text)=@_;
    $text =~ s/^\s+//g;
    $text =~ s/\s+$//g;
    return $text;
}

# from filename_utils.pl
sub filename_sans_directory {
    my ($path)=@_;
    if ($path =~ /(.+)\/([^\/]+)$/) {
	return $2;
    }
    return $path;
}

# from filename_utils.pl
sub filename_directory {
    my ($path)=@_;
    if ($path =~ /(.+)\/([^\/]+)$/) {
	return $1;
    }
    return "";
}

# from filename_utils.pl
sub filename_suffix {
    my ($path)=@_;
    if ($path =~ /^(.*)\.([^\.\/]*)$/) {
	return $2;
    }
    return "";
}

# from filename_utils.pl
sub filename_sans_suffix {
    my ($path)=@_;
    if ($path =~ /^(.*)\.([^\.\/]*)$/) {
	return $1;
    }
    return $path;
}

# from filename_utils.pl
sub filename_construct {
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

# from filename_utils.pl
sub get_cwd {
    my $ret= `pwd`;
    chomp $ret;
    return $ret;
}

# from filename_utils.pl
sub directory_get_files {
    my ($dir)=@_;
    $dir =~ s</$><>;
    opendir DIR, $dir || die "can't read directory $dir";
    my @tmp= readdir(DIR);
    closedir DIR;
    my @ret;
    foreach my $file (@tmp) {
	if ($file eq "." || $file eq "..") { next; }
	push @ret, $dir . "/" . $file;
    }
    return @ret;
}

# from filename_utils.pl
# works best if neither current directory nor PATH have been changed
sub get_full_executable_path {
    my $test;
    if ($0 =~ /\//) {
	$test= make_absolute($0);
	if (-x $test) {
	    return $test;
	}
    }
    foreach my $dir (split(/:/,$ENV{'PATH'})) {
	$test= make_absolute(filename_construct($dir, $0));
	if (-x $test) {
	    return $test;
	}
    }
    return $0;
}

# from filename_utils.pl
sub make_absolute {
    my ($filename)=@_;
    if (!($filename =~ /^\//)) {
	# Filename does not start with slash, so prepend current dir
	$filename = get_cwd() . "/" . $filename;
    }
    return filename_simplify($filename);
}

# from filename_utils.pl
# Return a relative reference from $fromdir to $filename
sub make_relative {
    my ($filename, $fromdir)=@_;
    $filename= make_absolute($filename);
    $fromdir= make_absolute($fromdir);

    # Remove leading "/"
    $filename =~ s<^/><>;
    $fromdir =~ s<^/><>;
    
    # Chop off same parents
    #
    # Example: before: file=usr/local/lib/foo  dir=usr/local/bin
    #          after:  file=lib/foo   dir=bin

    while (1) {
	my ($head_file, $newfilename)= ($filename =~ m<([^/]+)/(.+)>);
	my ($head_dir, $newfromdir)= ($fromdir =~ m<([^/]+)/(.+)>);
	if (defined($head_file) && defined($head_dir) &&
	    $head_file eq $head_dir) {
	    $filename= $newfilename;
	    $fromdir= $newfromdir;
	} else {
	    last;
	}
    }
    
    # Construct the relative reference
    # Example before: file=lib/foo  dir=bin,   after file=../lib/foo

    my @dirs= split(/\//, $fromdir);
    my $nlevels= scalar(@dirs);
    
    while ($nlevels--) {
	$filename = "../" . $filename;
    }

    return $filename;
}

# from filename_utils.pl
sub filename_simplify {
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
sub follow_symlinks {
    my ($filename)=@_;
    while (1) {
	my $link= readlink($filename);
	if (defined($link)) {
	    $filename= filename_simplify(
		    filename_construct(filename_directory($filename),
				       $link));
	} else {
	    return $filename;
	}
    }
}

1;
