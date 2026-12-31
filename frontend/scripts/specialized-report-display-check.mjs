import { test } from 'node:test'
import assert from 'node:assert/strict'
import { formatJournalAmount, topSpecialShowsContacts, topSpecialColumns, topSpecialCellValue } from '../src/features/reports/specializedReportDisplay.ts'

const result = {kind:'customers',format:'format1'}
const row = {rank:1,description:'Fixture Customer',qty:'-987654321.123456',amount:'123456789.9876',contact_person:'Fixture Contact',cnic:'0012345678901',contact:'03001234567'}

test('general journal groups the whole part without changing fractional digits or precision', () => {
  assert.equal(formatJournalAmount('123456789.9876'), '123,456,789.9876')
  assert.equal(formatJournalAmount('-987654321.123456'), '-987,654,321.123456')
  assert.equal(formatJournalAmount('9007199254740993.0001'), '9,007,199,254,740,993.0001')
  assert.equal(formatJournalAmount('0.0000'), '—')
  assert.equal(formatJournalAmount('-0.0000'), '—')
  assert.equal(formatJournalAmount('1000'), '1,000')
})

test('Top Special stored customer Format 1 uses one seven-column definition for preview and CSV', () => {
  const definitions = topSpecialColumns(topSpecialShowsContacts({kind:'customers',format:'format1'}, result))
  assert.deepEqual(definitions.map(c=>c.label), ['Sr #','DESCRIPTION','Contact Person','CNIC','Contact','QTY','AMOUNT'])
  assert.deepEqual(definitions.map(c=>topSpecialCellValue(row,c)), ['1','Fixture Customer','Fixture Contact','0012345678901','03001234567','-987654321.123456','123456789.9876'])
  assert.equal(topSpecialCellValue({...row,contact:null}, definitions[4]), '—')
})

test('standard, missing, mismatched or noncustomer report selections never show contact columns', () => {
  const cases = [
    [null,result], [{kind:'customers',format:'standard'},result],
    [{kind:'products',format:'format1'},result],
    [{kind:'customers',format:'format1'},{kind:'vendors',format:'format1'}],
    [{kind:'customers',format:'format1'},{kind:'customers',format:'standard'}],
  ]
  for(const [selection, response] of cases) {
    const definitions=topSpecialColumns(topSpecialShowsContacts(selection,response))
    assert.deepEqual(definitions.map(c=>c.key), ['rank','description','qty','amount'])
    assert.equal(definitions.map(c=>topSpecialCellValue(row,c)).includes(row.cnic),false)
  }
})
