This directory contains PERL scripts used for mail processing and alias
file generation.

setup-database.pl:  This is called by configure.pl to perform initial
		    setup of the database  

spamdam-mail-filter.pl:  This filter should be called by sendmail or other
                         mail transport agent

spamdam-update-aliases.pl:  This script updates an aliases file
                            (e.g. /etc/spamdam/spamdam-aliases for sendmail)
