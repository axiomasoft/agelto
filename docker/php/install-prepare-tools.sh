#!/bin/sh
set -eu

apt-get update
apt-get install -y --no-install-recommends \
    qpdf libreoffice-calc libreoffice-writer fonts-dejavu-core fonts-liberation \
    7zip unar poppler-utils tesseract-ocr tesseract-ocr-rus tesseract-ocr-eng \
    ocrmypdf ghostscript

mkdir -p /etc/libreoffice/registry
cat <<'XML' > /etc/libreoffice/registry/99-agelto-hardening.xcd
<?xml version="1.0"?>
<oor:data xmlns:oor="http://openoffice.org/2001/registry" xmlns:xs="http://www.w3.org/2001/XMLSchema">
  <oor:component-data oor:name="Common" oor:package="org.openoffice.Office">
    <node oor:name="Security">
      <node oor:name="Scripting">
        <prop oor:name="MacroSecurityLevel" oor:type="xs:int"><value>3</value></prop>
        <prop oor:name="DisableMacrosExecution" oor:type="xs:boolean"><value>true</value></prop>
      </node>
    </node>
  </oor:component-data>
  <oor:component-data oor:name="Calc" oor:package="org.openoffice.Office">
    <node oor:name="Content">
      <node oor:name="Update">
        <prop oor:name="Link" oor:type="xs:int"><value>2</value></prop>
      </node>
    </node>
  </oor:component-data>
</oor:data>
XML
chmod 0644 /etc/libreoffice/registry/99-agelto-hardening.xcd

apt-get clean
rm -rf /var/lib/apt/lists/*
