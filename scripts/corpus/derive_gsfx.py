"""Regenerate a synthetic GSFX sample without opening the original or any labels.

Pilot 27752, Data.xml, /Document/Chapters/Chapter[8]/Position[6] has
three distinct Tzr siblings before Tzm and two Mch with nested Tzm2022.
Chapter[1]/Position[3] has a local K alongside ExcludedKfs. Reduce both
structures to adjacent positions and supply independent fictional data.
"""
from pathlib import Path
from zipfile import ZipFile, ZipInfo


SAMPLE = 'resources/corpus/estimates/samples/EST-GSFX-PILOT-001.gsfx'
XML = """<?xml version="1.0" encoding="UTF-8"?>
<Document>
  <Koefficients><K Code="DOC" Caption="Общий" Value_OZ="1.31"/></Koefficients>
  <Chapters>
    <Chapter Caption="Учебная сборка">
      <Position Caption="Сборка модели" Number="71" Code="MODEL-A" Units="шт">
        <Quantity Result="1"/>
        <Resources>
          <Tzr Caption="Разметка" Code="A" Units="чел.-ч" Quantity="1.375"><PriceCurr Value="41"/></Tzr>
          <Tzr Caption="Сборка" Code="B" Units="чел.-ч" Quantity="2.625"><PriceCurr Value="43"/></Tzr>
          <Tzr Caption="Проверка" Code="C" Units="чел.-ч" Quantity="3.875"><PriceCurr Value="47"/></Tzr>
          <Tzm Caption="Операторы" Code="D" Units="чел.-ч" Quantity="0.625"/>
          <Mch Caption="Стенд" Code="E" Units="маш.-ч" Quantity="0.125">
            <PriceCurr Value="53"/><Tzm2022 Quantity="0.125" Price="59"/>
          </Mch>
          <Mch Caption="Привод" Code="F" Units="маш.-ч" Quantity="0.5">
            <PriceCurr Value="61"/><Tzm2022 Quantity="0.5" Price="67"/>
          </Mch>
          <Mat Caption="Заготовка" Code="G" Units="шт" Quantity="3"/>
        </Resources>
      </Position>
      <Position Caption="Настройка модели" Number="72" Code="MODEL-B" Units="шт">
        <Quantity Result="1"/>
        <Resources>
          <Tzr Caption="Наладка" Code="H" Units="чел.-ч" Quantity="1.125"><PriceCurr Value="71"/></Tzr>
        </Resources>
        <Koefficients><K Code="LOCAL" Caption="Местный" Value_OZ="1.17"/></Koefficients>
        <ExcludedKfs Value="DOC"/>
      </Position>
    </Chapter>
  </Chapters>
</Document>
"""


if __name__ == '__main__':
    # Stored entries and constant timestamps make bytes independent of zlib.
    with ZipFile(Path(__file__).resolve().parents[2] / SAMPLE, 'w') as archive:
        archive.writestr(ZipInfo('Properties.txt'), b'DocType=Local\r\n')
        archive.writestr(ZipInfo('Data.xml'), XML.encode('utf-8'))
