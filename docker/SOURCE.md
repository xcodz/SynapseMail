# Source code of the SynapseMail Docker image

The official SynapseMail image is built by `docker/Dockerfile` in https://github.com/xcodz/SynapseMail. It contains
three kinds of software, each under its own licence.

## 1. SynapseMail and the components it bundles

The files in `/var/www/synapsemail` are the signed release zip of the version named in the image label
`org.opencontainers.image.version`. Their source is the release tag in the repository and the file
`SynapseMail-<version>-corresponding-source.tar` attached to the GitHub release of that version
(https://github.com/xcodz/SynapseMail/releases). Their licences are in `/var/www/synapsemail/LICENSE`,
`/var/www/synapsemail/THIRD-PARTY-LICENSES.md` and `/var/www/synapsemail/licenses/`.

## 2. The base image: PHP and Apache

The image is built `FROM php:8.3-apache`, pinned by digest. The digest, the PHP version and the URL of the PHP
source tarball it was compiled from are in `/usr/local/share/synapsemail/BASE-IMAGE`. The base image is the Docker
Official Image built from https://github.com/docker-library/php; PHP is under the PHP License.

## 3. Debian packages

Every Debian package in the image is listed in `/usr/local/share/synapsemail/os-packages.tsv`: package, version,
source package, source version and architecture. Each package's copyright and licence file is
`/usr/share/doc/<package>/copyright` in the image.

The exact source of every listed package version stays available from the Debian snapshot archive:

- browse: `https://snapshot.debian.org/package/<source package>/<source version>/`
- or fetch it with `apt-get source <source package>=<source version>` after adding the snapshot archive as a
  `deb-src` line for the date the version was published.

For each release and each architecture of the image, `tools/docker-manifest.py` writes the full list with these
links (`SynapseMail_v<version>_docker-manifest-amd64.md`, `-arm64.md`) and an SBOM of the operating system packages
(`SynapseMail_v<version>_docker-os-amd64.sbom.json`, `-arm64.sbom.json`, CycloneDX 1.5). They are attached to the
GitHub release next to the zip.

To list the packages of an image you pulled:

    docker run --rm --entrypoint cat ghcr.io/xcodz/synapsemail:<version> /usr/local/share/synapsemail/os-packages.tsv
