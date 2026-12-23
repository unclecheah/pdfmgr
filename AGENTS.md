##	Project Overview
-	This PHP CLI program does 2 things:
	-	FPDI compatibility
		-	scan and detect pdf files incompatible with FPDI (I will use FPDI to combine pdfs)
			-	fpdf and fpdi libraries are provided
		-	allow a flag (perhaps -x) to convert the pdf to be FPDI compatible (after making a backup)
	-	sync files across multiple nodes
		-	files are more than just pdfs (there are other file types as well)
		-	folders to be considered are listed in a config.json file
		-	nodes consists of windows computers, SMB mounted drives, FTP sites
			-	details of nodes including drive letters and FTP logins are detailed in config.json file
		-	a command "init node1" generates a hash of all the files in node1 (stored in a hash file)
			-	on an remote (FTP) site, it should run on site and not download each file locally
		-	a command "update node1" should update node1 hash file with the any changes since the last init/update
		-	a command "sync node1 node2" compares file hashes between the two nodes and flag out the differences
		-	a command "sync -x node1 node2" copies the new/changed files from node1 to node2
-	example config.json
	{
		"version": 1,
		"ignore": [
			".git/",
			"*.tmp",
			".mscbackup/",
			"~$*",
			".DS_Store",
			"combined/",
			"archive/",
			"work/"
		],
		"nodes": {
			"shock": {
				"type": "local",
				"rootDir": "c:/data/music/choir"
			},
			"surface9": {
				"type": "local",
				"rootDir": "c:/data/music/choir"
			},
			"router": {
				"type": "local",
				"rootDir": "Z:/Music/choir"
			},
			"web": {
				"type": "ftps",
				"rootDir": "choir.unclecheah.com/data/music",
				"host": "unclecheah.com",
				"port": 21,
				"username": "unclecheah@unclecheah.com",
				"password": "uncle1218Pass",
				"verify_certificate": false,
				"verify_remote_contents": false,
				"timeout": 60
			},

			"testFile": {
				"type": "local",
				"rootDir": "c:/data/tmp/music"
			},
			"testWeb": {
				"type": "ftps",
				"rootDir": "test.unclecheah.com/music",
				"host": "unclecheah.com",
				"port": 21,
				"username": "unclecheah@unclecheah.com",
				"password": "uncle1218Pass",
				"verify_certificate": false,
				"verify_remote_contents": false,
				"timeout": 60
			}
		}
	}


##	Development approach
-	Ask before making changes.
-	Grill me for details.
-	Keep components small and re-usable.
-	Use classes where possible for ease of maintenance.
-	Keep a live MAP.md that maps out the app.

##	Coding conventions
-	prefer async/await over promise chains.
-	use tab for indentations.
