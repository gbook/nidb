# NeuroInformatics Database

## Overview

The Neuroinformatics Database (NiDB) is designed to store, retrieve, analyze, and share neuroimaging data. Modalities include MR, EEG, ET, video, genetics, assessment data, and any binary data. Subject demographics, family relationships, and data imported from RedCap can be stored and queried in the database.

### Features

* Package based installation: .rpm for RHEL, Rocky Linux, and AlmaLinux (versions 8, 9, and 10), and .deb for Debian (12 and 13) and Ubuntu (22.04 and 24.04)
* Store any neuroimaging data, including MR, CT, EEG, ET, Video, Task, GSR, Consent, MEG, TMS, and more
* Store any assessment data (paper-based tasks)
* Store clinical trial information (manage data across multiple days & dose times, etc)
* Built-in DICOM receiver. Send DICOM data from PACS or MRI directly to NiDB
* Bulk import of imaging data
* User and project based permissions, with project admin roles
* Search and manipulate data from subjects across projects
* Automated imaging analysis pipeline system
* "Mini-pipeline" module to process behavioral data files (extract timings)
* All stored data is searchable. Combine results from pipelines, QC output, behavioral data, and more in one searchable interface
* Export data to NFS, Web download, NDA (NIMH Data Archive format), or export to a remote NiDB server
* Export to squirrel format, and import squirrel packages containing MR data in NIfTI format
* Project level checklists for imaging data
* Automated motion correction and other QC for MRI data
* Calendar for scheduling equipment and rooms
* Usage reports and audits
* Intuitive, modern UI. Easy to use
* Import, store, and export non-imaging (assessment/observation) data, with project checklists
* Structured non-imaging data collection via instruments, surveys, and a data dictionary
* Store and interactively graph timeseries data (e.g. continuous datasource / wearable imports)
* On-demand imports from REDCap, and from Avicenna survey and datasource CSV files (with image import)
* Built-in, web-based DICOM viewer with overlays
* Modular quality control (MRIQC and custom QC modules)
* Export to BIDS, with protocol-to-BIDS mapping
* NDA submission management, with web download and FTP delivery of NDA packages
* REST-style API with per-user API keys for automation and server-to-server transfer
* Cluster/SLURM integration for pipeline processing
* Cluster monitor showing the CPU, memory, and load of each compute node, with 30 days of history

## Supported operating systems

NiDB is distributed as an `.rpm` package for Enterprise Linux and a `.deb` package for Debian and Ubuntu. Supported distributions:

* RHEL 8, 9, and 10
* Rocky Linux 8, 9, and 10
* AlmaLinux 8, 9, and 10
* CentOS Linux 8 (end-of-life)
* Debian 12 and 13
* Ubuntu 22.04 and 24.04

CentOS Stream is not supported. Earlier releases also targeted CentOS/RHEL 7 and Amazon Linux 2 / 2023; these are no longer maintained.

## Download and Install

* Current release: https://github.com/gbook/nidb/releases
* Installation instructions: https://docs.neuroinfodb.org/nidb/getting-started/installation

## Documentation

http://docs.neuroinfodb.org/nidb

## Support

Visit the NiDB's github <a href="https://github.com/gbook/nidb/issues">issues</a> page for more support.

## Publications

* Book GA, Anderson BM, Stevens MC, Glahn DC, Assaf M, Pearlson GD. Neuroinformatics Database (NiDB)--a modular, portable database for the storage, analysis, and sharing of neuroimaging data. Neuroinformatics. 2013 Oct;11(4):495-505. doi: 10.1007/s12021-013-9194-1. PMID: 23912507; PMCID: PMC3864015. https://pubmed.ncbi.nlm.nih.gov/23912507/
* Book GA, Stevens MC, Assaf M, Glahn DC, Pearlson GD. Neuroimaging data sharing on the neuroinformatics database platform. Neuroimage. 2016 Jan 1;124(Pt B):1089-1092. doi: 10.1016/j.neuroimage.2015.04.022. Epub 2015 Apr 16. PMID: 25888923; PMCID: PMC4608854. https://pubmed.ncbi.nlm.nih.gov/25888923/
