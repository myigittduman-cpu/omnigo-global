import test from 'node:test';
import assert from 'node:assert/strict';
import {
 listingMissingFields,listingMissingText,listingReviewMessage,listingReviewState
} from '../public/listing-draft-details.js';

test('a draft lists each required label once without mixing providers or dropping late fields',()=>{
 const fields=[' Renk ','',null,'Menşe','Renk','Paket desisi','Kargo','Malzeme','Model'];
 const result=listingMissingFields(fields);
 assert.deepEqual(result,['Renk','Menşe','Paket desisi','Kargo','Malzeme','Model']);
 assert.equal(listingMissingText(fields),'Eksik zorunlu alanlar · Renk, Menşe, Paket desisi, Kargo, Malzeme, Model');
 assert.equal(listingMissingText(['Ağırlık']),'Eksik zorunlu alanlar · Ağırlık');
 assert.equal(listingMissingText(undefined),'');
 assert.equal(listingMissingText({}),'');
 assert.equal(fields[0],' Renk ');
});

test('a batch row keeps the provider warning and avoids repeating the required fields',()=>{
 const row={missingFields:['Garanti','Paket desisi'],message:'Eksik zorunlu alanlar: Garanti, Paket desisi.'};
 assert.equal(listingReviewMessage(row),'');
 assert.equal(listingReviewMessage({...row,message:row.message+' Kategori değişti.'}),'Kategori değişti.');
 assert.equal(listingReviewMessage({message:'Taslak kaydedin.'}),'Taslak kaydedin.');
 assert.equal(listingReviewMessage({}),'');
});

test('only explicitly ready rows without missing fields can enter a batch submission',()=>{
 const rows=[
  {provider:'pttavm',state:'blocked',missingFields:['Paket desisi']},
  {provider:'n11',state:'ready'},
  {provider:'teknosa',state:'ready',missingFields:['Renk']},
  {provider:'mediamarkt',state:'existing'},
  {provider:'pazarama',state:'ready',missingFields:[]},
  {provider:'idefix',state:'waiting'}
 ];
 assert.deepEqual(rows.filter(row=>listingReviewState(row)==='ready').map(row=>row.provider),['n11','pazarama']);
 assert.equal(listingReviewState(rows[2]),'blocked');
 assert.equal(listingReviewState(rows[3]),'existing');
 assert.equal(listingReviewState(rows[5]),'waiting');
});
