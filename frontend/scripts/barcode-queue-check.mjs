import { test } from 'node:test'
import assert from 'node:assert/strict'
import { addProductsToQueue, filterBarcodeProducts, parseLabelQuantity, queueTotal, updateQueueQuantity, validateLabelCounts } from '../src/components/products/barcodeQueue.ts'
import { parseBarcodeGeometry, formatBarcodePrice } from '../src/components/products/barcodeLabelGeometry.ts'

const product = (id, number, sku = null, barcodes = 1) => ({ulid:id, product_number:number, sku, name:'Fixture '+id,barcodes:Array.from({length:barcodes},(_,i)=>({ulid:id+'B'+i,barcode:id+'-'+i,is_active:true,is_primary:i===0}))})
const opts = {includeSubBarcodes:false,addWithExisting:false}
const items = [product('1','000001','A101'),product('2','000002','B102'),product('3','AB003','C103'),product('4','900719925474099312345','D104')]

test('numeric Product # range uses digits and exact large numbers, never strips non-digits or coerces invalid bounds',()=>{
  assert.deepEqual(filterBarcodeProducts(items,'product_number','000001','000002').map(p=>p.ulid),['1','2'])
  assert.deepEqual(filterBarcodeProducts(items,'product_number','900719925474099312344','900719925474099312346').map(p=>p.ulid),['4'])
  for(const v of ['NaN','1e2','1.2','-1','A1','+1']) assert.throws(()=>filterBarcodeProducts(items,'product_number',v,'999'),/digits only/)
  assert.throws(()=>filterBarcodeProducts(items,'product_number','9','1'),/must not exceed/)
  assert.deepEqual(filterBarcodeProducts(items,'product_number','','').map(p=>p.ulid),['1','2','3','4'])
  assert.deepEqual(filterBarcodeProducts(items,'sku','a101','b102').map(p=>p.ulid),['1','2'])
  assert.throws(()=>filterBarcodeProducts(items,'sku','C','A'),/must not exceed/)
})
test('mixed missing barcodes are atomic; existing rows and valid batch are not partially changed',()=>{
  const existing=addProductsToQueue([], [items[0]],4,opts).queue
  assert.throws(()=>addProductsToQueue(existing,[items[0],items[1],product('5','000005',null,0)],2,{...opts,addWithExisting:true}),/No active barcode.*No products were added/)
  assert.equal(existing.length,1);assert.equal(existing[0].quantity,4)
  assert.equal(queueTotal(addProductsToQueue(existing,[items[0],items[1]],2,opts).queue),6)
  assert.equal(queueTotal(addProductsToQueue(existing,[items[0],items[1]],2,{...opts,addWithExisting:true}).queue),8)
})
test('per product cap includes sub-barcodes; total job cap is exact and quantity editing never clamps',()=>{
  const multi=product('M','000100',null,2)
  assert.throws(()=>addProductsToQueue([], [multi],500,{...opts,includeSubBarcodes:true}),/999 labels/)
  const prior=addProductsToQueue([], [multi],499,{...opts,includeSubBarcodes:true}).queue
  assert.equal(queueTotal(prior),998)
  assert.throws(()=>updateQueueQuantity(prior,prior[0].id,501),/999 labels/)
  assert.equal(queueTotal(updateQueueQuantity(prior,prior[0].id,500)),999)
  assert.throws(()=>addProductsToQueue(prior,[multi],1,{...opts,includeSubBarcodes:true,addWithExisting:true}),/999 labels/)
  const many=Array.from({length:5},(_,i)=>product('X'+i,String(i)))
  const queue=addProductsToQueue([],many,999,opts).queue
  const total=addProductsToQueue(queue,[product('Y','77')],5,opts).queue
  assert.equal(queueTotal(total),5000)
  assert.throws(()=>addProductsToQueue(total,[product('Z','78')],1,opts),/5,000/)
  assert.throws(()=>validateLabelCounts([{productKey:'A',productName:'A',quantity:500},{productKey:'A',productName:'A',quantity:500}]),/999 labels/)
  for(const invalid of ['','0','1.5','1000','1e2','-1']) assert.throws(()=>parseLabelQuantity(invalid),/whole number/)
  for(const invalid of ['','0','1.5','1000','1e2','-1']) assert.throws(()=>updateQueueQuantity(prior,prior[0].id,invalid),/whole number/)
  assert.equal(prior[0].quantity,499)
})
test('calibration geometry rejects invalid/blank input and price stays exact for preview and print',()=>{
  assert.deepEqual(parseBarcodeGeometry('-5','10','1.3'),{marginLeftMm:-5,marginTopMm:10,scaleFactor:1.3})
  for(const bad of ['','abc','11','-6','1e0']) assert.throws(()=>parseBarcodeGeometry(bad,'0','1'),/Left margin/)
  for(const bad of ['','0.69','1.31','Infinity']) assert.throws(()=>parseBarcodeGeometry('0','0',bad),/Scale Factor/)
  assert.equal(formatBarcodePrice('9007199254740993.005'),'9007199254740993.01')
  assert.equal(formatBarcodePrice('12.9949'),'12.99');assert.equal(formatBarcodePrice('12.999'),'13.00')
  assert.equal(formatBarcodePrice('0.0000'),'0.00');assert.throws(()=>formatBarcodePrice('invalid'),/invalid/)
})
